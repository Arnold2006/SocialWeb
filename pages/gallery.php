<?php
/*
 * Private Community Website Software
 * Copyright (c) 2026 Ole Rasmussen
 *
 * Licensed under the MIT License.
 * See the LICENSE file for details.
 */
/**
 * gallery.php — User gallery with categories, albums, and media
 * Structure: Gallery → Category → Album → Media
 */

declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_login();

$currentUser  = current_user();
$galleryOwner = sanitise_int($_GET['user_id'] ?? (int)$currentUser['id']);
$categoryId   = sanitise_int($_GET['cat'] ?? 0);
$albumId      = sanitise_int($_GET['album'] ?? 0);
$openPhotoId  = sanitise_int($_GET['photo'] ?? 0);
$gotoCommentId = sanitise_int($_GET['goto_comment'] ?? 0);
$isOwn        = ((int)$currentUser['id'] === $galleryOwner);

$owner = db_row('SELECT id, username, avatar_path FROM users WHERE id = ? AND is_banned = 0', [$galleryOwner]);
if (!$owner) {
    flash_set('error', 'User not found.');
    redirect(SITE_URL . '/pages/members.php');
}

// Privacy gate — view_photos
if (!$isOwn && !is_admin() && !PrivacyService::canView((int) $currentUser['id'], $galleryOwner, 'view_photos')) {
    flash_set('error', 'This user\'s photos are private.');
    redirect(SITE_URL . '/pages/profile.php?id=' . $galleryOwner);
}

$pageTitle = $owner['username'] . "'s Gallery";

// Helper: build gallery base URL
$galleryBase = SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner;

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isOwn) {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    switch ($action) {
        case 'create_category':
            $title = sanitise_string($_POST['title'] ?? '', 255);
            if ($title) {
                db_insert(
                    'INSERT INTO album_categories (user_id, title) VALUES (?, ?)',
                    [(int)$currentUser['id'], $title]
                );
                flash_set('success', 'Category created.');
            }
            redirect($galleryBase);
            break;

        case 'rename_category':
            $cId   = sanitise_int($_POST['category_id'] ?? 0);
            $title = sanitise_string($_POST['title'] ?? '', 255);
            if ($title && $cId) {
                db_exec(
                    'UPDATE album_categories SET title = ? WHERE id = ? AND user_id = ?',
                    [$title, $cId, (int)$currentUser['id']]
                );
                flash_set('success', 'Category renamed.');
            }
            redirect($galleryBase . '&cat=' . $cId);
            break;

        case 'delete_category':
            $cId = sanitise_int($_POST['category_id'] ?? 0);
            if ($cId) {
                // Unlink albums from this category before deleting it
                db_exec(
                    'UPDATE albums SET category_id = NULL WHERE category_id = ? AND user_id = ?',
                    [$cId, (int)$currentUser['id']]
                );
                db_exec(
                    'UPDATE album_categories SET is_deleted = 1 WHERE id = ? AND user_id = ?',
                    [$cId, (int)$currentUser['id']]
                );
                flash_set('success', 'Category deleted.');
            }
            redirect($galleryBase);
            break;

        case 'create_album':
            $title = sanitise_string($_POST['title'] ?? '', 255);
            $cId   = sanitise_int($_POST['category_id'] ?? 0);
            if ($title) {
                $catId = $cId ?: null;
                db_insert(
                    'INSERT INTO albums (user_id, category_id, title) VALUES (?, ?, ?)',
                    [(int)$currentUser['id'], $catId, $title]
                );
                flash_set('success', 'Album created.');
            }
            redirect($cId ? $galleryBase . '&cat=' . $cId : $galleryBase);
            break;

        case 'rename_album':
            $aId   = sanitise_int($_POST['album_id'] ?? 0);
            $title = sanitise_string($_POST['title'] ?? '', 255);
            if ($aId && $title) {
                db_exec(
                    'UPDATE albums SET title = ? WHERE id = ? AND user_id = ?',
                    [$title, $aId, (int)$currentUser['id']]
                );
                flash_set('success', 'Album renamed.');
            }
            redirect($galleryBase . '&album=' . $aId);
            break;

        case 'edit_description':
            $aId  = sanitise_int($_POST['album_id'] ?? 0);
            $desc = sanitise_html($_POST['description'] ?? '', 50000);
            if ($aId) {
                db_exec(
                    'UPDATE albums SET description = ? WHERE id = ? AND user_id = ?',
                    [$desc ?: null, $aId, (int)$currentUser['id']]
                );
                flash_set('success', 'Album description updated.');
            }
            redirect($galleryBase . '&album=' . $aId);
            break;

        case 'move_album':
            $aId       = sanitise_int($_POST['album_id'] ?? 0);
            $newCat    = sanitise_int($_POST['new_category_id'] ?? 0);
            $sourceCat = sanitise_int($_POST['source_category_id'] ?? 0);
            if ($aId) {
                $newCatId = $newCat ?: null;
                // Verify the target category belongs to the owner (or is null)
                if ($newCatId !== null) {
                    $catCheck = db_row(
                        'SELECT id FROM album_categories WHERE id = ? AND user_id = ? AND is_deleted = 0',
                        [$newCatId, (int)$currentUser['id']]
                    );
                    if (!$catCheck) {
                        $newCatId = null;
                    }
                }
                db_exec(
                    'UPDATE albums SET category_id = ? WHERE id = ? AND user_id = ?',
                    [$newCatId, $aId, (int)$currentUser['id']]
                );
                flash_set('success', 'Album moved.');
            }
            // Redirect back to the source category if triggered from albums grid,
            // otherwise redirect to the album detail view.
            if ($sourceCat) {
                redirect($galleryBase . '&cat=' . $sourceCat);
            } else {
                redirect($galleryBase . '&album=' . $aId);
            }
            break;

        case 'delete_album':
            $aId = sanitise_int($_POST['album_id'] ?? 0);
            $cId = sanitise_int($_POST['category_id'] ?? 0);
            if ($aId) {
                db_exec(
                    'UPDATE albums SET is_deleted = 1 WHERE id = ? AND user_id = ?',
                    [$aId, (int)$currentUser['id']]
                );
                flash_set('success', 'Album deleted.');
            }
            redirect($cId ? $galleryBase . '&cat=' . $cId : $galleryBase);
            break;

        case 'set_album_privacy':
            $aId     = sanitise_int($_POST['album_id'] ?? 0);
            $cId     = sanitise_int($_POST['category_id'] ?? 0);
            $privacy = $_POST['privacy'] ?? '';
            $allowed = ['everybody', 'members', 'friends_only', 'only_me'];
            if ($aId && in_array($privacy, $allowed, true)) {
                db_exec(
                    'UPDATE albums SET privacy = ? WHERE id = ? AND user_id = ?',
                    [$privacy, $aId, (int)$currentUser['id']]
                );
                flash_set('success', 'Album privacy updated.');
            }
            redirect($cId ? $galleryBase . '&cat=' . $cId : $galleryBase);
            break;

        case 'upload_media':
            $isAjax     = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
                          && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
            $aId        = sanitise_int($_POST['album_id'] ?? 0);
            // When JS sends multiple batches, only create the wall post on the last one
            $createPost = ($_POST['create_post'] ?? '1') !== '0';
            $isAiGenerated = !empty($_POST['is_ai_generated']);
            $uploaded = 0;
            $errors   = [];
            $uploadedMediaIds = [];
            if (!empty($_FILES['media']['name'][0])) {
                $files = $_FILES['media'];
                $count = count($files['name']);

                for ($i = 0; $i < $count; $i++) {
                    $fileName = $files['name'][$i] ?: ('File #' . ($i + 1));
                    if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                        $errors[] = $fileName . ': ' . upload_error_message($files['error'][$i]);
                        continue;
                    }
                    $file = [
                        'name'     => $files['name'][$i],
                        'type'     => $files['type'][$i],
                        'tmp_name' => $files['tmp_name'][$i],
                        'error'    => $files['error'][$i],
                        'size'     => $files['size'][$i],
                    ];
                    $finfo    = new finfo(FILEINFO_MIME_TYPE);
                    $mimeType = $finfo->file($file['tmp_name']);
                    try {
                        if (in_array($mimeType, ALLOWED_IMAGE_TYPES, true)) {
                            $res = process_image_upload($file, (int)$currentUser['id'], $aId, $isAiGenerated);
                        } elseif (audio_upload_is_audio((string)$file['tmp_name'], (string)$fileName)) {
                            $res = process_audio_upload($file, (int)$currentUser['id'], $aId);
                        } elseif (in_array($mimeType, ALLOWED_VIDEO_TYPES, true)) {
                            $res = process_video_upload($file, (int)$currentUser['id'], $aId, (string)($_POST['video_thumb_' . $i] ?? ''));
                        } else {
                            $res = ['ok' => false, 'error' => 'Unsupported file type.'];
                        }
                    } catch (Throwable $ex) {
                        error_log('Gallery upload error for file "' . $fileName . '": ' . $ex->getMessage());
                        $res = ['ok' => false, 'error' => 'An unexpected error occurred during processing.'];
                    }
                    if ($res['ok']) {
                        $uploaded++;
                        if (!empty($res['media_id'])) {
                            $uploadedMediaIds[] = $res['media_id'];
                        }
                    } else {
                        $errors[] = $fileName . ': ' . $res['error'];
                    }
                }
            }

            // Create a system wall post announcing the upload
            if ($uploaded > 0 && $aId > 0 && !empty($uploadedMediaIds) && $createPost) {
                $uploadAlbum = db_row(
                    'SELECT title FROM albums WHERE id = ? AND user_id = ? AND is_deleted = 0',
                    [$aId, (int)$currentUser['id']]
                );
                if ($uploadAlbum) {
                    create_album_upload_post(
                        (int)$currentUser['id'],
                        $aId,
                        $uploadAlbum['title'],
                        $uploaded,
                        $uploadedMediaIds
                    );
                }
            }

            $redirectUrl = SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner . '&album=' . $aId;
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode([
                    'ok'       => $uploaded > 0,
                    'uploaded' => $uploaded,
                    'errors'   => $errors,
                    'redirect' => $redirectUrl,
                ]);
                exit;
            }
            if ($uploaded > 0) {
                flash_set('success', $uploaded . ' file(s) uploaded successfully.');
            }
            foreach ($errors as $err) {
                flash_set('error', $err);
            }
            redirect($redirectUrl);
            break;

        case 'set_cover':
            $aId     = sanitise_int($_POST['album_id'] ?? 0);
            $mediaId = sanitise_int($_POST['media_id'] ?? 0);
            $media   = db_row(
                'SELECT * FROM media WHERE id = ? AND user_id = ? AND is_deleted = 0 AND type IN ("image", "video", "audio")',
                [$mediaId, (int)$currentUser['id']]
            );
            $album   = db_row(
                'SELECT * FROM albums WHERE id = ? AND user_id = ? AND is_deleted = 0',
                [$aId, (int)$currentUser['id']]
            );

            if ($media && $album) {
                $coverPath = null;
                $crop      = [];
                if (isset($_POST['cover_crop_x'], $_POST['cover_crop_y'], $_POST['cover_crop_w'], $_POST['cover_crop_h'])
                    && is_numeric($_POST['cover_crop_x']) && is_numeric($_POST['cover_crop_y'])
                    && is_numeric($_POST['cover_crop_w']) && is_numeric($_POST['cover_crop_h'])) {
                    $crop = [
                        'x' => (int)$_POST['cover_crop_x'],
                        'y' => (int)$_POST['cover_crop_y'],
                        'w' => (int)$_POST['cover_crop_w'],
                        'h' => (int)$_POST['cover_crop_h'],
                    ];
                }
                if (!empty($crop) && $crop['w'] > 0 && $crop['h'] > 0) {
                    $result = process_cover_crop($media, $crop);
                    if ($result['ok']) {
                        $coverPath = $result['cover_path'];
                    }
                }

                // Delete the previous cropped cover file if one exists
                if (!empty($album['cover_path'])) {
                    cover_delete_file($album['cover_path']);
                }

                db_exec(
                    'UPDATE albums SET cover_id = ?, cover_path = ? WHERE id = ? AND user_id = ?',
                    [$mediaId, $coverPath, $aId, (int)$currentUser['id']]
                );
                flash_set('success', 'Album cover updated.');
            }
            redirect(SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner . '&album=' . $aId);
            break;

        case 'delete_media':
            $mediaId = sanitise_int($_POST['media_id'] ?? 0);
            $mediaToDelete = db_row(
                'SELECT * FROM media WHERE id = ? AND user_id = ? AND is_deleted = 0',
                [$mediaId, (int)$currentUser['id']]
            );
            if ($mediaToDelete) {
                db_exec(
                    'UPDATE media SET is_deleted = 1 WHERE id = ? AND user_id = ?',
                    [$mediaId, (int)$currentUser['id']]
                );
                media_delete_files($mediaToDelete);
            }
            flash_set('success', 'Media deleted.');
            redirect(SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner . '&album=' . $albumId);
            break;

        case 'move_media':
            $mediaId       = sanitise_int($_POST['media_id'] ?? 0);
            $targetAlbumId = sanitise_int($_POST['target_album_id'] ?? 0);
            if ($mediaId && $targetAlbumId) {
                $mediaRow = db_row(
                    'SELECT * FROM media WHERE id = ? AND user_id = ? AND is_deleted = 0',
                    [$mediaId, (int)$currentUser['id']]
                );
                $targetAlbum = db_row(
                    'SELECT id FROM albums WHERE id = ? AND user_id = ? AND is_deleted = 0',
                    [$targetAlbumId, (int)$currentUser['id']]
                );
                if ($mediaRow && $targetAlbum) {
                    db_exec(
                        'UPDATE media SET album_id = ? WHERE id = ? AND user_id = ?',
                        [$targetAlbumId, $mediaId, (int)$currentUser['id']]
                    );
                    flash_set('success', 'Media moved.');
                    redirect(SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner . '&album=' . $targetAlbumId);
                }
            }
            redirect(SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner . '&album=' . $albumId);
            break;
    }
}

// Load categories for this gallery owner
$categories = db_query(
    'SELECT c.*,
        (SELECT COUNT(*) FROM albums WHERE category_id = c.id AND is_deleted = 0) AS album_count
     FROM album_categories c
     WHERE c.user_id = ? AND c.is_deleted = 0
     ORDER BY c.created_at ASC',
    [$galleryOwner]
);

// Load albums for the current category
$albums = [];
if ($categoryId > 0) {
    $albums = db_query(
        'SELECT a.*, (SELECT COUNT(*) FROM media WHERE album_id = a.id AND is_deleted = 0) AS media_count
         FROM albums a
         WHERE a.user_id = ? AND a.category_id = ? AND a.is_deleted = 0
         ORDER BY a.created_at DESC',
        [$galleryOwner, $categoryId]
    );
}

// Load uncategorised albums (category_id IS NULL) for the root gallery view
$uncategorizedAlbums = [];
if ($categoryId === 0 && $albumId === 0) {
    $uncategorizedAlbums = db_query(
        'SELECT a.*, (SELECT COUNT(*) FROM media WHERE album_id = a.id AND is_deleted = 0) AS media_count
         FROM albums a
         WHERE a.user_id = ? AND a.category_id IS NULL AND a.is_deleted = 0
         ORDER BY a.created_at DESC',
        [$galleryOwner]
    );

    // Pre-fetch cover media and first-image thumbnails for all uncategorized albums
    // in bulk to avoid N+1 queries in the template loop.
    $uncatCoverMedia   = [];  // cover_id -> {thumb_path, thumbnail_path}
    $uncatFirstImages  = [];  // album_id -> {thumb_path, thumbnail_path}

    if (!empty($uncategorizedAlbums)) {
        $uncatAlbumIds = array_column($uncategorizedAlbums, 'id');
        $coverIds      = array_filter(array_column($uncategorizedAlbums, 'cover_id'));

        if (!empty($coverIds)) {
            $ph   = implode(',', array_fill(0, count($coverIds), '?'));
            $rows = db_query(
                "SELECT id, thumb_path, thumbnail_path FROM media WHERE id IN ($ph) AND is_deleted = 0",
                array_values($coverIds)
            );
            foreach ($rows as $row) {
                $uncatCoverMedia[(int)$row['id']] = $row;
            }
        }

        // Fetch the earliest media item per album (for albums that lack a cover)
        $ph   = implode(',', array_fill(0, count($uncatAlbumIds), '?'));
        $rows = db_query(
            "SELECT m.album_id, m.thumb_path, m.thumbnail_path
               FROM media m
               JOIN (
                   SELECT album_id, MIN(id) AS min_id
                   FROM media
                   WHERE album_id IN ($ph) AND is_deleted = 0
                   GROUP BY album_id
               ) sub ON m.id = sub.min_id",
            $uncatAlbumIds
        );
        foreach ($rows as $row) {
            $uncatFirstImages[(int)$row['album_id']] = $row;
        }
    }
}

// Load media for selected album (first page only)
$mediaItems  = [];
$mediaTotal  = 0;
$mediaLimit  = 25;
if ($albumId > 0) {
    // If a specific photo must be auto-opened (e.g. from a notification link),
    // extend the initial batch so that photo is guaranteed to be in the DOM.
    if ($openPhotoId > 0) {
        $targetCreatedAt = db_val(
            'SELECT created_at FROM media WHERE id = ? AND album_id = ? AND user_id = ? AND is_deleted = 0',
            [$openPhotoId, $albumId, $galleryOwner]
        );
        if ($targetCreatedAt !== null) {
            // Photos are sorted DESC by created_at, so all photos with
            // created_at >= target appear earlier in the list than the target.
            // Counting them gives the number of items that precede (or equal)
            // the target in the sorted result, so loading that many items
            // guarantees the target photo is rendered on the first page.
            // Cap at 200 to avoid loading an unreasonably large batch for
            // very large albums where the target photo is near the end.
            $photoRank = (int) db_val(
                'SELECT COUNT(*) FROM media WHERE album_id = ? AND user_id = ? AND is_deleted = 0 AND created_at >= ?',
                [$albumId, $galleryOwner, $targetCreatedAt]
            );
            $mediaLimit = min(200, max($mediaLimit, $photoRank));
        }
    }
    $mediaTotal = (int) db_val(
        'SELECT COUNT(*) FROM media WHERE album_id = ? AND user_id = ? AND is_deleted = 0',
        [$albumId, $galleryOwner]
    );
    $mediaItems = db_query(
        'SELECT m.*,
            (SELECT COUNT(*) FROM likes WHERE media_id = m.id)
              + (SELECT COUNT(*) FROM likes l2 JOIN posts p2 ON l2.post_id = p2.id
                 WHERE p2.media_id = m.id AND p2.is_deleted = 0) AS like_count,
            (SELECT COUNT(*) FROM comments WHERE media_id = m.id AND is_deleted = 0)
              + (SELECT COUNT(*) FROM comments c2 JOIN posts p3 ON c2.post_id = p3.id
                 WHERE p3.media_id = m.id AND p3.is_deleted = 0 AND c2.is_deleted = 0) AS comment_count
         FROM media m
         WHERE m.album_id = ? AND m.user_id = ? AND m.is_deleted = 0
         ORDER BY m.created_at DESC
         LIMIT ' . (int)$mediaLimit,
        [$albumId, $galleryOwner]
    );
}

// Load all albums for the move-media modal (only needed in album view for owners)
$allOwnerAlbums = [];
if ($albumId > 0 && $isOwn) {
    $allOwnerAlbums = db_query(
        'SELECT a.id, a.title, c.title AS category_title
         FROM albums a
         LEFT JOIN album_categories c ON c.id = a.category_id AND c.is_deleted = 0
         WHERE a.user_id = ? AND a.is_deleted = 0 AND a.id != ?
         ORDER BY c.title ASC, a.title ASC',
        [$galleryOwner, $albumId]
    );
}

include SITE_ROOT . '/includes/header.php';
?>

<div class="two-col-layout">

    <!-- ── Left Column ─────────────────────────────────────────── -->
    <aside class="col-left">
        <?php include SITE_ROOT . '/includes/sidebar_widgets.php'; ?>
    </aside>

    <!-- ── Right Column ────────────────────────────────────────── -->
    <main class="col-right gallery-layout">

    <div class="gallery-header">
        <img src="<?= e(avatar_url($owner, 'small')) ?>" alt="" width="40" height="40" class="avatar avatar-small">
        <h1><?= e($owner['username']) ?>'s Gallery</h1>
    </div>

    <!-- Breadcrumb navigation -->
    <nav class="gallery-breadcrumb" aria-label="Gallery navigation">
        <?php
        $currentAlbum    = null;
        $currentCategory = null;
        if ($albumId > 0) {
            $currentAlbum = db_row('SELECT * FROM albums WHERE id = ? AND user_id = ? AND is_deleted = 0', [$albumId, $galleryOwner]);
            if (!$currentAlbum) {
                flash_set('error', 'Album not found.');
                redirect($galleryBase);
            }
            // Per-album privacy enforcement
            if (!$isOwn) {
                $albumPrivacy = $currentAlbum['privacy'] ?? 'members';
                // Note: require_login() at the top guarantees the viewer is an authenticated member,
                // so both 'everybody' and 'members' levels grant access here.
                $canViewAlbum = match($albumPrivacy) {
                    'everybody', 'members' => true,
                    'friends_only' => FriendshipService::areFriends((int)$currentUser['id'], $galleryOwner),
                    'only_me'      => false,
                    default        => true,
                };
                if (!$canViewAlbum) {
                    flash_set('error', 'This album is private.');
                    redirect($galleryBase);
                }
            }
            if ($currentAlbum['category_id']) {
                $currentCategory = db_row('SELECT * FROM album_categories WHERE id = ? AND is_deleted = 0', [(int)$currentAlbum['category_id']]);
            }
        } elseif ($categoryId > 0) {
            $currentCategory = db_row('SELECT * FROM album_categories WHERE id = ? AND user_id = ? AND is_deleted = 0', [$categoryId, $galleryOwner]);
            if (!$currentCategory) {
                flash_set('error', 'Category not found.');
                redirect($galleryBase);
            }
        }
        ?>
        <a href="<?= e($galleryBase) ?>">Gallery</a>
        <?php if ($currentCategory): ?>
        <span class="breadcrumb-sep">›</span>
        <a href="<?= e($galleryBase . '&cat=' . (int)$currentCategory['id']) ?>"><?= e($currentCategory['title']) ?></a>
        <?php endif; ?>
        <?php if ($currentAlbum): ?>
        <span class="breadcrumb-sep">›</span>
        <span><?= e($currentAlbum['title']) ?></span>
        <?php endif; ?>
    </nav>

    <?php if ($albumId > 0 && $currentAlbum): ?>
    <!-- ── Media view ─────────────────────────────────────────── -->
    <div class="album-view">
        <div class="album-view-header">
            <?php
            $backUrl = $currentCategory
                ? $galleryBase . '&cat=' . (int)$currentCategory['id']
                : $galleryBase;
            ?>
            <a href="<?= e($backUrl) ?>" class="btn btn-secondary btn-sm">← Back</a>
            <h2><?= e($currentAlbum['title']) ?></h2>

            <?php if ($isOwn): ?>
            <div class="album-header-actions">
                <?php if ((int)$currentUser['id'] === $galleryOwner): ?>
                <!-- Download album as ZIP -->
                <a href="<?= e(SITE_URL . '/modules/gallery/download_album.php?album_id=' . (int)$currentAlbum['id']) ?>"
                   class="btn btn-secondary btn-sm">Download ZIP</a>
                <?php endif; ?>
                <!-- Rename album -->
                <button type="button" class="btn btn-secondary btn-sm"
                        data-toggle="rename-album-form-<?= (int)$currentAlbum['id'] ?>">Rename</button>
                <!-- Edit description -->
                <button type="button" class="btn btn-secondary btn-sm"
                        data-toggle="edit-description-form-<?= (int)$currentAlbum['id'] ?>">Edit Description</button>
                <!-- Move album -->
                <button type="button" class="btn btn-secondary btn-sm"
                        data-toggle="move-album-form-<?= (int)$currentAlbum['id'] ?>">Move to Category</button>
                <!-- Bulk AI badge -->
                <button type="button" class="btn btn-secondary btn-sm bulk-ai-toggle-btn"
                        data-album-id="<?= (int)$currentAlbum['id'] ?>"
                        data-value="1"
                        title="Mark all images as AI generated">
                    <span class="ai-badge-mini">AI</span> Mark All as AI
                </button>
                <button type="button" class="btn btn-secondary btn-sm bulk-ai-toggle-btn"
                        data-album-id="<?= (int)$currentAlbum['id'] ?>"
                        data-value="0"
                        title="Remove AI label from all images">
                    <span class="ai-badge-mini">AI</span> Remove All AI
                </button>
            </div>

            <div id="rename-album-form-<?= (int)$currentAlbum['id'] ?>" class="hidden inline-form-row">
                <form method="POST" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="rename_album">
                    <input type="hidden" name="album_id" value="<?= (int)$currentAlbum['id'] ?>">
                    <input type="text" name="title" value="<?= e($currentAlbum['title']) ?>" required maxlength="255">
                    <button type="submit" class="btn btn-primary btn-sm">Save</button>
                </form>
            </div>

            <div id="edit-description-form-<?= (int)$currentAlbum['id'] ?>" class="hidden inline-form-row">
                <form method="POST" id="album-desc-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="edit_description">
                    <input type="hidden" name="album_id" value="<?= (int)$currentAlbum['id'] ?>">

                    <!-- Toolbar -->
                    <div class="blog-toolbar" id="album-desc-toolbar" role="toolbar" aria-label="Description formatting">
                        <button type="button" class="blog-tb-btn" data-cmd="bold"               title="Bold"><b>B</b></button>
                        <button type="button" class="blog-tb-btn" data-cmd="italic"             title="Italic"><i>I</i></button>
                        <button type="button" class="blog-tb-btn" data-cmd="underline"          title="Underline"><u>U</u></button>
                        <button type="button" class="blog-tb-btn" data-cmd="strikeThrough"      title="Strikethrough"><s>S</s></button>
                        <span class="blog-tb-sep"></span>
                        <button type="button" class="blog-tb-btn" data-cmd="formatBlock" data-val="h2" title="Heading 2">H2</button>
                        <button type="button" class="blog-tb-btn" data-cmd="formatBlock" data-val="h3" title="Heading 3">H3</button>
                        <span class="blog-tb-sep"></span>
                        <button type="button" class="blog-tb-btn" data-cmd="insertUnorderedList" title="Bullet list">&#8226;&#8212;</button>
                        <button type="button" class="blog-tb-btn" data-cmd="insertOrderedList"   title="Numbered list">1&#8212;</button>
                        <button type="button" class="blog-tb-btn" data-cmd="formatBlock" data-val="blockquote" title="Blockquote">&#10078;</button>
                        <span class="blog-tb-sep"></span>
                        <button type="button" class="blog-tb-btn" id="album-desc-link-btn" title="Insert link">&#128279;</button>
                    </div>

                    <!-- Editable content area -->
                    <div id="album-desc-editor"
                         class="blog-editor"
                         contenteditable="true"
                         role="textbox"
                         aria-multiline="true"
                         aria-label="Album description"
                         data-placeholder="Add a description…"><?php
                        $descInit = $currentAlbum['description'] ?? '';
                        echo strip_tags($descInit) === $descInit
                            ? nl2br(e($descInit))
                            : sanitise_html($descInit);
                    ?></div>

                    <!-- Hidden field populated by JS before submit -->
                    <textarea name="description" id="album-desc-hidden" style="display:none" aria-hidden="true"></textarea>

                    <button type="submit" class="btn btn-primary btn-sm" style="margin-top:0.5rem">Save</button>
                </form>
            </div>

            <div id="move-album-form-<?= (int)$currentAlbum['id'] ?>" class="hidden inline-form-row">
                <form method="POST" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="move_album">
                    <input type="hidden" name="album_id" value="<?= (int)$currentAlbum['id'] ?>">
                    <select name="new_category_id">
                        <option value="0">(No category)</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?= (int)$cat['id'] ?>"
                            <?= ((int)$currentAlbum['category_id'] === (int)$cat['id']) ? 'selected' : '' ?>>
                            <?= e($cat['title']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-primary btn-sm">Move</button>
                </form>
            </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($currentAlbum['description'])): ?>
        <?php $albumDesc = $currentAlbum['description']; ?>
        <div class="album-description card">
            <?= strip_tags($albumDesc) === $albumDesc
                ? nl2br(linkify($albumDesc))
                : sanitise_html($albumDesc) ?>
        </div>
        <?php endif; ?>

        <?php if ($isOwn): ?>
        <!-- Multi-file dropzone upload -->
        <div class="dropzone" id="gallery-dropzone">
            <div class="dropzone-inner">
                <div class="dropzone-icon">📷</div>
                <p>Drop images, videos or MP3s here, or <span class="dropzone-link">click to browse</span></p>
                <p class="muted">JPG, PNG, GIF, WebP · Max <?= (int)(MAX_UPLOAD_BYTES / 1024 / 1024) ?> MB · MP4, WebM · Max <?= (int)(MAX_VIDEO_BYTES / 1024 / 1024) ?> MB · MP3 · Max <?= (int)(MAX_AUDIO_BYTES / 1024 / 1024) ?> MB · Multiple files allowed</p>
            </div>
            <div class="dropzone-previews" id="dropzone-previews"></div>
            <form method="POST" enctype="multipart/form-data" id="gallery-upload-form"
                  data-batch-size="<?= MAX_UPLOAD_FILES ?>"
                  data-batch-bytes="<?= MAX_UPLOAD_BATCH_BYTES ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="upload_media">
                <input type="hidden" name="album_id" value="<?= $albumId ?>">
                <input type="file" id="gallery-file-input" name="media[]"
                       accept="image/*,video/mp4,video/webm,audio/mpeg,.mp3" class="sr-only" multiple>
                <label class="ai-generated-checkbox" id="ai-generated-label" style="display:none">
                    <input type="checkbox" name="is_ai_generated" value="1" id="ai-generated-input">
                    <span class="ai-badge-mini">AI</span> These images are AI generated
                </label>
                <button type="submit" id="gallery-upload-btn" class="btn btn-primary" style="display:none">
                    Upload Selected Files
                </button>
            </form>
        </div>
        <?php endif; ?>

        <?php $hasMoreMedia = $mediaTotal > $mediaLimit; ?>
        <div class="media-grid" id="lightbox-gallery"
             data-album-id="<?= $albumId ?>"
             data-user-id="<?= $galleryOwner ?>"
             data-offset="<?= count($mediaItems) ?>"
             data-has-more="<?= $hasMoreMedia ? '1' : '0' ?>"
             <?php if ($openPhotoId > 0): ?>data-open-photo="<?= $openPhotoId ?>"<?php endif; ?>
             <?php if ($gotoCommentId > 0): ?>data-goto-comment="<?= $gotoCommentId ?>"<?php endif; ?>>
            <?php if (empty($mediaItems)): ?>
            <p class="empty-state">No media in this album yet.</p>
            <?php else: ?>
                <?php foreach ($mediaItems as $media): ?>
                <?php $isCover = ((int)$media['id'] === (int)($currentAlbum['cover_id'] ?? 0)); ?>
                <?php include SITE_ROOT . '/modules/gallery/media_item.php'; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php if ($hasMoreMedia): ?>
        <div id="media-load-sentinel" class="media-load-sentinel" aria-hidden="true"></div>
        <div id="media-load-spinner" class="media-load-spinner" style="display:none" role="status" aria-label="Loading more media" aria-live="polite">
            <span class="media-load-spinner-dot"></span>
            <span class="media-load-spinner-dot"></span>
            <span class="media-load-spinner-dot"></span>
        </div>
        <?php endif; ?>
    </div>

    <!-- Cover Crop Modal -->
    <?php if ($isOwn): ?>
    <div id="cover-crop-modal" class="crop-modal" style="display:none"
         role="dialog" aria-modal="true" aria-label="Set Album Cover">
        <div class="crop-modal-inner">
            <h3>Set Album Cover</h3>
            <p class="muted">Drag inside the selection to reposition it. Drag outside to draw a new square crop area.</p>
            <canvas id="cover-crop-canvas"></canvas>
            <form method="POST" id="cover-crop-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="set_cover">
                <input type="hidden" name="album_id" id="cover-album-id" value="">
                <input type="hidden" name="media_id" id="cover-media-id" value="">
                <input type="hidden" name="cover_crop_x" id="cover-crop-x">
                <input type="hidden" name="cover_crop_y" id="cover-crop-y">
                <input type="hidden" name="cover_crop_w" id="cover-crop-w">
                <input type="hidden" name="cover_crop_h" id="cover-crop-h">
                <div class="crop-modal-actions">
                    <button type="button" id="cover-crop-cancel" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Cover</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Move Media Modal -->
    <?php if ($isOwn): ?>
    <div id="move-media-modal" class="crop-modal" style="display:none"
         role="dialog" aria-modal="true" aria-label="Move Media to Another Album">
        <div class="crop-modal-inner">
            <h3>Move to Another Album</h3>
            <form method="POST" id="move-media-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="move_media">
                <input type="hidden" name="media_id" id="move-media-id" value="">
                <div style="margin-bottom:1rem">
                    <label for="move-target-album" style="display:block;margin-bottom:0.35rem;font-weight:600">Destination album</label>
                    <select name="target_album_id" id="move-target-album" style="width:100%">
                        <?php
                        $lastCat = false;
                        foreach ($allOwnerAlbums as $a):
                            $catLabel = $a['category_title'] ?? null;
                            if ($catLabel !== $lastCat):
                                if ($lastCat !== false) echo '</optgroup>';
                                echo '<optgroup label="' . e($catLabel ?? '(Uncategorised)') . '">';
                                $lastCat = $catLabel;
                            endif;
                        ?>
                        <option value="<?= (int)$a['id'] ?>"><?= e($a['title']) ?></option>
                        <?php endforeach; ?>
                        <?php if ($lastCat !== false) echo '</optgroup>'; ?>
                    </select>
                </div>
                <div class="crop-modal-actions">
                    <button type="button" id="move-media-cancel" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">Move</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php elseif ($categoryId > 0 && $currentCategory): ?>
    <!-- ── Albums in category ──────────────────────────────────── -->
    <?php if ($isOwn): ?>
    <div class="gallery-actions">
        <form method="POST" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_album">
            <input type="hidden" name="category_id" value="<?= $categoryId ?>">
            <input type="text" name="title" placeholder="New album name…" required maxlength="255">
            <button type="submit" class="btn btn-primary btn-sm">Create Album</button>
        </form>

        <!-- Rename category -->
        <button type="button" class="btn btn-secondary btn-sm"
                data-toggle="rename-cat-form">Rename Category</button>
        <div id="rename-cat-form" class="hidden inline-form-row">
            <form method="POST" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="rename_category">
                <input type="hidden" name="category_id" value="<?= $categoryId ?>">
                <input type="text" name="title" value="<?= e($currentCategory['title']) ?>" required maxlength="255">
                <button type="submit" class="btn btn-primary btn-sm">Save</button>
            </form>
        </div>

        <!-- Delete category -->
        <form method="POST" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_category">
            <input type="hidden" name="category_id" value="<?= $categoryId ?>">
            <button type="submit" class="btn btn-danger btn-sm"
                    data-confirm="Delete this category? Albums inside will become uncategorised.">Delete Category</button>
        </form>
    </div>
    <?php endif; ?>

    <div class="albums-grid">
        <?php if (empty($albums)): ?>
        <p class="empty-state">No albums in this category yet.</p>
        <?php else: ?>
            <?php foreach ($albums as $album): ?>
            <div class="album-card">
                <a href="<?= e(SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner . '&album=' . (int)$album['id']) ?>">
                    <div class="album-cover">
                        <?php
                        $coverUrl = null;
                        if (!empty($album['cover_path'])) {
                            $coverUrl = SITE_URL . $album['cover_path'];
                        } elseif (!empty($album['cover_id'])) {
                            $coverMedia = db_row(
                                'SELECT thumb_path, thumbnail_path FROM media WHERE id = ? AND is_deleted = 0',
                                [(int)$album['cover_id']]
                            );
                            if ($coverMedia) {
                                if (!empty($coverMedia['thumb_path'])) {
                                    $coverUrl = get_media_url($coverMedia, 'thumb');
                                } elseif (!empty($coverMedia['thumbnail_path'])) {
                                    $coverUrl = get_media_url($coverMedia, 'thumbnail');
                                }
                            }
                        }
                        if (!$coverUrl) {
                            $firstImg = db_row(
                                'SELECT thumb_path, thumbnail_path FROM media WHERE album_id = ? AND is_deleted = 0 ORDER BY created_at ASC LIMIT 1',
                                [(int)$album['id']]
                            );
                            if ($firstImg) {
                                if (!empty($firstImg['thumb_path'])) {
                                    $coverUrl = get_media_url($firstImg, 'thumb');
                                } elseif (!empty($firstImg['thumbnail_path'])) {
                                    $coverUrl = get_media_url($firstImg, 'thumbnail');
                                }
                            }
                        }
                        ?>
                        <?php if ($coverUrl): ?>
                        <img src="<?= e($coverUrl) ?>" alt="" loading="lazy">
                        <?php else: ?>
                        <div class="album-cover-placeholder">📁</div>
                        <?php endif; ?>
                    </div>
                    <h3 class="album-title"><?= e($album['title']) ?></h3>
                    <p class="album-count"><?= (int)$album['media_count'] ?> items</p>
                </a>
                <?php if ($isOwn): ?>
                <div class="album-actions">
                    <?php if ((int)$currentUser['id'] === $galleryOwner): ?>
                    <!-- Download album as ZIP -->
                    <a href="<?= e(SITE_URL . '/modules/gallery/download_album.php?album_id=' . (int)$album['id']) ?>"
                       class="btn btn-secondary btn-xs">Download ZIP</a>
                    <?php endif; ?>
                    <!-- Move album -->
                    <button type="button" class="btn btn-secondary btn-xs"
                            data-toggle="move-album-card-form-<?= (int)$album['id'] ?>">Move</button>
                    <div id="move-album-card-form-<?= (int)$album['id'] ?>" class="hidden inline-form-row">
                        <form method="POST" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="move_album">
                            <input type="hidden" name="album_id" value="<?= (int)$album['id'] ?>">
                            <input type="hidden" name="source_category_id" value="<?= $categoryId ?>">
                            <select name="new_category_id">
                                <option value="0">(No category)</option>
                                <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>"
                                    <?= ((int)$album['category_id'] === (int)$cat['id']) ? 'selected' : '' ?>>
                                    <?= e($cat['title']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-primary btn-xs">Move</button>
                        </form>
                    </div>
                    <!-- Delete album -->
                    <form method="POST" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_album">
                        <input type="hidden" name="album_id" value="<?= (int)$album['id'] ?>">
                        <input type="hidden" name="category_id" value="<?= $categoryId ?>">
                        <button type="submit" class="btn btn-danger btn-xs"
                                data-confirm="Delete album?">Delete</button>
                    </form>
                    <!-- Security / privacy -->
                    <button type="button" class="btn btn-secondary btn-xs"
                            data-toggle="security-album-card-form-<?= (int)$album['id'] ?>">Security</button>
                    <div id="security-album-card-form-<?= (int)$album['id'] ?>" class="hidden inline-form-row">
                        <form method="POST" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="set_album_privacy">
                            <input type="hidden" name="album_id" value="<?= (int)$album['id'] ?>">
                            <input type="hidden" name="category_id" value="<?= $categoryId ?>">
                            <select name="privacy">
                                <?php foreach (PrivacyService::LABELS as $pVal => $pLabel): ?>
                                <option value="<?= $pVal ?>"<?= ($album['privacy'] ?? 'members') === $pVal ? ' selected' : '' ?>><?= $pLabel ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-primary btn-xs">Save</button>
                        </form>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php else: ?>
    <!-- ── Categories view (top level) ────────────────────────── -->
    <?php if ($isOwn): ?>
    <div class="gallery-actions">
        <form method="POST" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_category">
            <input type="text" name="title" placeholder="New category name…" required maxlength="255">
            <button type="submit" class="btn btn-primary btn-sm">Create Category</button>
        </form>
    </div>
    <?php endif; ?>

    <div class="albums-grid">
        <?php if (empty($categories)): ?>
        <p class="empty-state">No categories yet.<?= $isOwn ? ' Create one above to get started.' : '' ?></p>
        <?php else: ?>
            <?php foreach ($categories as $cat): ?>
            <div class="album-card">
                <a href="<?= e($galleryBase . '&cat=' . (int)$cat['id']) ?>">
                    <div class="album-cover">
                        <?php
                        // Show the first album cover image found in this category
                        $catCover = null;
                        $firstAlbum = db_row(
                            'SELECT cover_path, cover_id, id FROM albums WHERE category_id = ? AND user_id = ? AND is_deleted = 0 ORDER BY created_at ASC LIMIT 1',
                            [(int)$cat['id'], $galleryOwner]
                        );
                        if ($firstAlbum) {
                            if (!empty($firstAlbum['cover_path'])) {
                                $catCover = SITE_URL . $firstAlbum['cover_path'];
                            } elseif (!empty($firstAlbum['cover_id'])) {
                                $cm = db_row('SELECT thumb_path, thumbnail_path FROM media WHERE id = ? AND is_deleted = 0', [(int)$firstAlbum['cover_id']]);
                                if ($cm) {
                                    if (!empty($cm['thumb_path'])) {
                                        $catCover = get_media_url($cm, 'thumb');
                                    } elseif (!empty($cm['thumbnail_path'])) {
                                        $catCover = get_media_url($cm, 'thumbnail');
                                    }
                                }
                            }
                            if (!$catCover) {
                                $fi = db_row('SELECT thumb_path, thumbnail_path FROM media WHERE album_id = ? AND is_deleted = 0 ORDER BY created_at ASC LIMIT 1', [(int)$firstAlbum['id']]);
                                if ($fi) {
                                    if (!empty($fi['thumb_path'])) {
                                        $catCover = get_media_url($fi, 'thumb');
                                    } elseif (!empty($fi['thumbnail_path'])) {
                                        $catCover = get_media_url($fi, 'thumbnail');
                                    }
                                }
                            }
                        }
                        ?>
                        <?php if ($catCover): ?>
                        <img src="<?= e($catCover) ?>" alt="" loading="lazy">
                        <?php else: ?>
                        <div class="album-cover-placeholder">🗂️</div>
                        <?php endif; ?>
                    </div>
                    <h3 class="album-title"><?= e($cat['title']) ?></h3>
                    <p class="album-count"><?= (int)$cat['album_count'] ?> album<?= (int)$cat['album_count'] !== 1 ? 's' : '' ?></p>
                </a>
                <?php if ($isOwn): ?>
                <div class="album-actions">
                    <form method="POST" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_category">
                        <input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
                        <button type="submit" class="btn btn-danger btn-xs"
                                data-confirm="Delete this category? Albums inside will become uncategorised.">Delete</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php if (!empty($uncategorizedAlbums)): ?>
    <!-- ── Uncategorised albums (e.g. "Wall Images") ──────────── -->
    <h2 class="gallery-section-heading">Albums</h2>
    <div class="albums-grid">
        <?php foreach ($uncategorizedAlbums as $album): ?>
        <div class="album-card">
            <a href="<?= e(SITE_URL . '/pages/gallery.php?user_id=' . $galleryOwner . '&album=' . (int)$album['id']) ?>">
                <div class="album-cover">
                    <?php
                    $coverUrl = null;
                    if (!empty($album['cover_path'])) {
                        $coverUrl = SITE_URL . $album['cover_path'];
                    } elseif (!empty($album['cover_id'])) {
                        $cm = $uncatCoverMedia[(int)$album['cover_id']] ?? null;
                        if ($cm) {
                            if (!empty($cm['thumb_path'])) {
                                $coverUrl = get_media_url($cm, 'thumb');
                            } elseif (!empty($cm['thumbnail_path'])) {
                                $coverUrl = get_media_url($cm, 'thumbnail');
                            }
                        }
                    }
                    if (!$coverUrl) {
                        $fi = $uncatFirstImages[(int)$album['id']] ?? null;
                        if ($fi) {
                            if (!empty($fi['thumb_path'])) {
                                $coverUrl = get_media_url($fi, 'thumb');
                            } elseif (!empty($fi['thumbnail_path'])) {
                                $coverUrl = get_media_url($fi, 'thumbnail');
                            }
                        }
                    }
                    ?>
                    <?php if ($coverUrl): ?>
                    <img src="<?= e($coverUrl) ?>" alt="" loading="lazy">
                    <?php else: ?>
                    <div class="album-cover-placeholder">📁</div>
                    <?php endif; ?>
                </div>
                <h3 class="album-title"><?= e($album['title']) ?></h3>
                <p class="album-count"><?= (int)$album['media_count'] ?> item<?= (int)$album['media_count'] !== 1 ? 's' : '' ?></p>
            </a>
            <?php if ($isOwn): ?>
            <div class="album-actions">
                <?php if ((int)$currentUser['id'] === $galleryOwner): ?>
                <!-- Download album as ZIP -->
                <a href="<?= e(SITE_URL . '/modules/gallery/download_album.php?album_id=' . (int)$album['id']) ?>"
                   class="btn btn-secondary btn-xs">Download ZIP</a>
                <?php endif; ?>
                <!-- Move album to a category -->
                <button type="button" class="btn btn-secondary btn-xs"
                        data-toggle="move-uncat-album-form-<?= (int)$album['id'] ?>">Move</button>
                <div id="move-uncat-album-form-<?= (int)$album['id'] ?>" class="hidden inline-form-row">
                    <form method="POST" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="move_album">
                        <input type="hidden" name="album_id" value="<?= (int)$album['id'] ?>">
                        <input type="hidden" name="source_category_id" value="0">
                        <select name="new_category_id">
                            <option value="0">(No category)</option>
                            <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>"><?= e($cat['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-primary btn-xs">Move</button>
                    </form>
                </div>
                <!-- Delete album -->
                <form method="POST" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_album">
                    <input type="hidden" name="album_id" value="<?= (int)$album['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-xs"
                            data-confirm="Delete album?">Delete</button>
                </form>
                <!-- Security / privacy -->
                <button type="button" class="btn btn-secondary btn-xs"
                        data-toggle="security-uncat-album-form-<?= (int)$album['id'] ?>">Security</button>
                <div id="security-uncat-album-form-<?= (int)$album['id'] ?>" class="hidden inline-form-row">
                    <form method="POST" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="set_album_privacy">
                        <input type="hidden" name="album_id" value="<?= (int)$album['id'] ?>">
                        <select name="privacy">
                            <?php foreach (PrivacyService::LABELS as $pVal => $pLabel): ?>
                            <option value="<?= $pVal ?>"<?= ($album['privacy'] ?? 'members') === $pVal ? ' selected' : '' ?>><?= $pLabel ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-primary btn-xs">Save</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    </main>

</div><!-- /.two-col-layout -->
<?php if ($albumId > 0): ?>
<script src="<?= ASSETS_URL ?>/js/masonry_layout.js"></script>
<script src="<?= ASSETS_URL ?>/js/gallery_infinite_scroll.js"></script>
<?php endif; ?>
<?php if ($albumId > 0 && $isOwn): ?>
<script src="<?= ASSETS_URL ?>/js/album_desc_editor.js"></script>
<?php endif; ?>

<?php include SITE_ROOT . '/includes/footer.php'; ?>

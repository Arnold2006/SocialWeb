<?php
/*
 * Private Community Website Software
 * Copyright (c) 2026 Ole Rasmussen
 *
 * Licensed under the MIT License.
 * See the LICENSE file for details.
 */
/**
 * auth.php — Authentication helpers (login, logout, guards)
 */

declare(strict_types=1);

/** Album titles used for wall media uploaded by a user. */
const WALL_IMAGES_ALBUM = 'Wall Images';
const WALL_VIDEOS_ALBUM = 'Wall Videos';
const WALL_AUDIO_ALBUM  = 'Wall Music';

/**
 * Return current logged-in user row or null.
 */
function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    try {
        $user = db_row(
            'SELECT id, username, full_name, email, role, avatar_path, bio, theme_mode, is_banned, created_at
             FROM users WHERE id = ? AND is_banned = 0 LIMIT 1',
            [(int) $_SESSION['user_id']]
        );
    } catch (\Throwable $e) {
        // Column may not exist before migration 031 has been applied
        $user = db_row(
            'SELECT id, username, full_name, email, role, avatar_path, bio, is_banned, created_at
             FROM users WHERE id = ? AND is_banned = 0 LIMIT 1',
            [(int) $_SESSION['user_id']]
        );
    }

    $cached = $user ?: null;
    return $cached;
}

/**
 * Check if a user is logged in.
 */
function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * Check if the current user has the admin role.
 */
function is_admin(): bool
{
    $user = current_user();
    return $user !== null && $user['role'] === 'admin';
}

/**
 * Redirect to login if not authenticated.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: ' . SITE_URL . '/pages/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? ''));
        exit;
    }
}

/**
 * Require admin role; redirect to wall on failure.
 */
function require_admin(): void
{
    require_login();
    if (!is_admin()) {
        header('Location: ' . SITE_URL . '/pages/index.php');
        exit;
    }
}

/**
 * Attempt to log a user in.
 *
 * @param string $usernameOrEmail
 * @param string $password
 * @return array|null  User row on success, null on failure
 */
function login(string $usernameOrEmail, string $password): ?array
{
    // Fetch by username or email
    $user = db_row(
        'SELECT * FROM users WHERE (username = ? OR email = ?) AND is_banned = 0 LIMIT 1',
        [$usernameOrEmail, $usernameOrEmail]
    );

    if ($user === null) {
        return null;
    }

    if (!password_verify($password, $user['password'])) {
        return null;
    }

    // Rehash if needed (e.g. cost change)
    if (password_needs_rehash($user['password'], PASSWORD_BCRYPT)) {
        $newHash = password_hash($password, PASSWORD_BCRYPT);
        db_exec('UPDATE users SET password = ? WHERE id = ?', [$newHash, $user['id']]);
    }

    // Establish session
    session_regenerate_id(true);
    $_SESSION['user_id']    = $user['id'];
    $_SESSION['username']   = $user['username'];
    $_SESSION['role']       = $user['role'];

    // Update last login timestamp
    db_exec('UPDATE users SET last_login = NOW() WHERE id = ?', [$user['id']]);

    return $user;
}

/**
 * Destroy the current session (logout).
 */
function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

/**
 * Register a new user using an invite code.
 *
 * @param string $username
 * @param string $full_name
 * @param string $email
 * @param string $password   Plain-text, will be hashed
 * @param string $inviteCode
 * @return array{ok: bool, error: string}
 */
function register_user(string $username, string $full_name, string $email, string $password, string $inviteCode): array
{
    // Validate invite
    $invite = db_row(
        'SELECT * FROM invites WHERE code = ? AND is_disabled = 0
         AND (expires_at IS NULL OR expires_at > NOW())
         AND uses < max_uses LIMIT 1',
        [$inviteCode]
    );

    if ($invite === null) {
        return ['ok' => false, 'error' => 'Invalid or expired invite code.'];
    }

    // Check uniqueness
    if (db_val('SELECT COUNT(*) FROM users WHERE username = ?', [$username]) > 0) {
        return ['ok' => false, 'error' => 'Username already taken.'];
    }

    if (db_val('SELECT COUNT(*) FROM users WHERE email = ?', [$email]) > 0) {
        return ['ok' => false, 'error' => 'Email already registered.'];
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);

    $userId = db_insert(
        'INSERT INTO users (username, full_name, email, password, invite_id) VALUES (?, ?, ?, ?, ?)',
        [$username, $full_name !== '' ? $full_name : null, $email, $hash, $invite['id']]
    );

    // Increment invite usage
    db_exec('UPDATE invites SET uses = uses + 1 WHERE id = ?', [$invite['id']]);

    // Mark all existing threads as read so new users start with a clean slate
    // (no unread indications on first login)
    db_exec(
        'INSERT INTO forum_reads (user_id, thread_id, read_at)
         SELECT ?, id, NOW() FROM forum_threads WHERE is_deleted = 0',
        [(int) $userId]
    );

    // Create default gallery structure for the new user:
    //   "Main" category  →  WALL_IMAGES_ALBUM album
    //                    →  WALL_VIDEOS_ALBUM album
    //                    →  WALL_AUDIO_ALBUM album
    // Wrapped in try/catch so a gallery setup failure never prevents registration.
    try {
        $mainCatId = (int) db_insert(
            'INSERT INTO album_categories (user_id, title) VALUES (?, ?)',
            [(int) $userId, 'Main']
        );
        if ($mainCatId > 0) {
            $imgRows = db_exec(
                'INSERT INTO albums (user_id, category_id, title) VALUES (?, ?, ?)',
                [(int) $userId, $mainCatId, WALL_IMAGES_ALBUM]
            );
            if ($imgRows === 0) {
                error_log("register_user: failed to create '" . WALL_IMAGES_ALBUM . "' album for user {$userId}");
            }
            $vidRows = db_exec(
                'INSERT INTO albums (user_id, category_id, title) VALUES (?, ?, ?)',
                [(int) $userId, $mainCatId, WALL_VIDEOS_ALBUM]
            );
            if ($vidRows === 0) {
                error_log("register_user: failed to create '" . WALL_VIDEOS_ALBUM . "' album for user {$userId}");
            }
            $audRows = db_exec(
                'INSERT INTO albums (user_id, category_id, title) VALUES (?, ?, ?)',
                [(int) $userId, $mainCatId, WALL_AUDIO_ALBUM]
            );
            if ($audRows === 0) {
                error_log("register_user: failed to create '" . WALL_AUDIO_ALBUM . "' album for user {$userId}");
            }
        } else {
            error_log("register_user: failed to create 'Main' album category for user {$userId}");
        }
    } catch (\Throwable $e) {
        error_log('register_user: gallery setup failed for user ' . $userId . ': ' . $e->getMessage());
    }

    return ['ok' => true, 'error' => '', 'user_id' => (int) $userId];
}

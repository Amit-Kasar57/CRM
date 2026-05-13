<?php
/**
 * Auth handlers: login, me, refresh, logout, change_password, update_profile
 */

function handle_login(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');

    $b        = body();
    $username = s($b['username'] ?? '');
    $password = $b['password'] ?? '';

    if (!$username || !$password) {
        respond(false, 'Username and password are required.', [], 400, 'ERR_VALIDATION');
    }

    $db   = getDB();
    $stmt = $db->prepare("SELECT id, username, password_hash, full_name, email, role, is_active, token_version
                           FROM crm_users WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user || !$user['is_active'] || !password_verify($password, $user['password_hash'])) {
        error_log('[MobileAPI] Failed login attempt for username: ' . $username);
        respond(false, 'Invalid username or password.', [], 401, 'ERR_AUTH');
    }

    $tv          = (int)($user['token_version'] ?? 0);
    $accessToken = jwt_create([
        'uid'  => (int)$user['id'],
        'role' => $user['role'],
        'tv'   => $tv,
        'iat'  => time(),
        'exp'  => time() + MOBILE_ACCESS_TTL,
    ]);

    $refreshToken     = bin2hex(random_bytes(32));
    $refreshTokenHash = hash('sha256', $refreshToken);
    $refreshExpires   = date('Y-m-d H:i:s', time() + MOBILE_REFRESH_TTL);

    $db->prepare("UPDATE crm_users
                     SET last_login = NOW(),
                         refresh_token = ?,
                         refresh_token_expires_at = ?
                   WHERE id = ?")
       ->execute([$refreshTokenHash, $refreshExpires, $user['id']]);

    respond(true, 'Login successful.', [
        'access_token'       => $accessToken,
        'refresh_token'      => $refreshToken,
        'expires_in'         => MOBILE_ACCESS_TTL,
        'refresh_expires_in' => MOBILE_REFRESH_TTL,
        'user'               => [
            'id'        => (int)$user['id'],
            'username'  => $user['username'],
            'full_name' => $user['full_name'],
            'email'     => $user['email'],
            'role'      => $user['role'],
        ],
    ]);
}

function handle_me(): void
{
    $claims = auth_required();
    $db     = getDB();
    $stmt   = $db->prepare("SELECT id, username, full_name, email, role, last_login
                             FROM crm_users WHERE id = ? LIMIT 1");
    $stmt->execute([$claims['uid']]);
    $user = $stmt->fetch();
    if (!$user) respond(false, 'User not found.', [], 404, 'ERR_NOT_FOUND');
    respond(true, 'OK', ['user' => $user]);
}

function handle_refresh(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');

    $b            = body();
    $refreshToken = s($b['refresh_token'] ?? '');
    if (!$refreshToken) respond(false, 'refresh_token is required.', [], 400, 'ERR_VALIDATION');

    $hash = hash('sha256', $refreshToken);
    $db   = getDB();
    $stmt = $db->prepare("SELECT id, username, full_name, email, role, is_active,
                                  token_version, refresh_token_expires_at
                           FROM crm_users WHERE refresh_token = ? LIMIT 1");
    $stmt->execute([$hash]);
    $user = $stmt->fetch();

    if (!$user || !$user['is_active']) {
        respond(false, 'Invalid refresh token.', [], 401, 'ERR_AUTH');
    }
    if (empty($user['refresh_token_expires_at']) || strtotime($user['refresh_token_expires_at']) < time()) {
        respond(false, 'Refresh token expired. Please log in again.', [], 401, 'ERR_AUTH');
    }

    $tv          = (int)$user['token_version'];
    $accessToken = jwt_create([
        'uid'  => (int)$user['id'],
        'role' => $user['role'],
        'tv'   => $tv,
        'iat'  => time(),
        'exp'  => time() + MOBILE_ACCESS_TTL,
    ]);

    $newRefresh     = bin2hex(random_bytes(32));
    $newRefreshHash = hash('sha256', $newRefresh);
    $newExpires     = date('Y-m-d H:i:s', time() + MOBILE_REFRESH_TTL);

    $db->prepare("UPDATE crm_users SET refresh_token = ?, refresh_token_expires_at = ? WHERE id = ?")
       ->execute([$newRefreshHash, $newExpires, $user['id']]);

    respond(true, 'Token refreshed.', [
        'access_token'       => $accessToken,
        'refresh_token'      => $newRefresh,
        'expires_in'         => MOBILE_ACCESS_TTL,
        'refresh_expires_in' => MOBILE_REFRESH_TTL,
    ]);
}

function handle_logout(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $db->prepare("UPDATE crm_users
                     SET token_version = token_version + 1,
                         refresh_token = NULL,
                         refresh_token_expires_at = NULL
                   WHERE id = ?")
       ->execute([$claims['uid']]);

    $pushToken = s($b['push_token'] ?? '');
    try {
        if ($pushToken) {
            $db->prepare("DELETE FROM device_tokens WHERE user_id = ? AND push_token = ?")
               ->execute([$claims['uid'], $pushToken]);
        } else {
            $db->prepare("DELETE FROM device_tokens WHERE user_id = ?")
               ->execute([$claims['uid']]);
        }
    } catch (Throwable $e) {
        error_log('[MobileAPI] Device token cleanup error (logout): ' . $e->getMessage());
    }

    respond(true, 'Logged out successfully.');
}

function handle_change_password(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims          = auth_required();
    $db              = getDB();
    $b               = body();
    $currentPassword = $b['current_password'] ?? '';
    $newPassword     = $b['new_password'] ?? '';

    if (!$currentPassword || !$newPassword) {
        respond(false, 'current_password and new_password are required.', [], 400, 'ERR_VALIDATION');
    }
    if (strlen($newPassword) < 8) {
        respond(false, 'New password must be at least 8 characters.', [], 400, 'ERR_VALIDATION');
    }

    $stmt = $db->prepare("SELECT id, password_hash FROM crm_users WHERE id = ? LIMIT 1");
    $stmt->execute([$claims['uid']]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
        respond(false, 'Current password is incorrect.', [], 401, 'ERR_AUTH');
    }

    $db->prepare("UPDATE crm_users
                     SET password_hash = ?,
                         token_version = token_version + 1,
                         refresh_token = NULL,
                         refresh_token_expires_at = NULL
                   WHERE id = ?")
       ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $claims['uid']]);

    respond(true, 'Password changed. Please log in again with your new password.');
}

function handle_update_profile(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $sets   = [];
    $params = [];

    if (array_key_exists('full_name', $b)) {
        $fullName = s($b['full_name']);
        if (!$fullName) respond(false, 'full_name cannot be empty.', [], 400, 'ERR_VALIDATION');
        $sets[]   = 'full_name = ?';
        $params[] = $fullName;
    }

    if (array_key_exists('email', $b)) {
        $email = strtolower(s($b['email']));
        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            respond(false, 'Invalid email address.', [], 400, 'ERR_VALIDATION');
        }
        $sets[]   = 'email = ?';
        $params[] = $email ?: null;
    }

    if (array_key_exists('username', $b)) {
        $username = s($b['username']);
        if (!$username) respond(false, 'username cannot be empty.', [], 400, 'ERR_VALIDATION');
        $chk = $db->prepare("SELECT id FROM crm_users WHERE username = ? AND id <> ? LIMIT 1");
        $chk->execute([$username, $claims['uid']]);
        if ($chk->fetch()) respond(false, 'Username already taken.', [], 409, 'ERR_CONFLICT');
        $sets[]   = 'username = ?';
        $params[] = $username;
    }

    if (empty($sets)) respond(false, 'No fields provided to update.', [], 400, 'ERR_VALIDATION');

    $params[] = $claims['uid'];
    $db->prepare("UPDATE crm_users SET " . implode(', ', $sets) . " WHERE id = ?")
       ->execute($params);

    $stmt = $db->prepare("SELECT id, username, full_name, email, role FROM crm_users WHERE id = ? LIMIT 1");
    $stmt->execute([$claims['uid']]);

    respond(true, 'Profile updated.', ['user' => $stmt->fetch()]);
}

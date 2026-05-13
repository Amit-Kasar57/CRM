<?php
/**
 * Admin user read handlers: users, me
 */

function admin_users(array $user): void
{
    admin_require_role($user);
    $db = getDB();

    $users = $db->query("
        SELECT id, username, full_name, email, role, is_active, last_login
        FROM   crm_users
        ORDER  BY id ASC
    ")->fetchAll();

    respond(true, 'OK', ['users' => $users, 'total' => count($users)]);
}

function admin_me(array $user): void
{
    respond(true, 'OK', ['user' => $user]);
}

// ── Mutations ─────────────────────────────────────────────────────────────────

function admin_user_create(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $username = s($b['username']  ?? '');
    $password = $b['password']    ?? '';
    $fullName = s($b['full_name'] ?? '');
    $email    = strtolower(s($b['email'] ?? ''));
    $role     = in_array($b['role'] ?? '', ['admin','staff'], true) ? $b['role'] : 'staff';

    if (!$username) respond(false, 'username is required.', [], 400, 'ERR_VALIDATION');
    if (!$fullName) respond(false, 'full_name is required.', [], 400, 'ERR_VALIDATION');
    if (!$password) respond(false, 'password is required.', [], 400, 'ERR_VALIDATION');
    if (strlen($password) < 8) respond(false, 'Password must be at least 8 characters.', [], 400, 'ERR_VALIDATION');
    if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(false, 'Invalid email address.', [], 400, 'ERR_VALIDATION');
    }

    $chk = $db->prepare("SELECT id FROM crm_users WHERE username = ? LIMIT 1");
    $chk->execute([$username]);
    if ($chk->fetch()) respond(false, 'Username already exists.', [], 409, 'ERR_CONFLICT');

    $db->prepare("INSERT INTO crm_users (username, password_hash, full_name, email, role, is_active) VALUES (?,?,?,?,?,1)")
       ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $fullName, $email ?: null, $role]);

    respond(true, 'User created.', ['user_id' => (int)$db->lastInsertId()], 201);
}

function admin_user_update(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id FROM crm_users WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) respond(false, 'User not found.', [], 404, 'ERR_NOT_FOUND');

    $sets   = [];
    $params = [];

    if (array_key_exists('full_name', $b)) {
        $fn = s($b['full_name']);
        if (!$fn) respond(false, 'full_name cannot be empty.', [], 400, 'ERR_VALIDATION');
        $sets[]   = 'full_name = ?';
        $params[] = $fn;
    }
    if (array_key_exists('email', $b)) {
        $em = strtolower(s($b['email']));
        if ($em && !filter_var($em, FILTER_VALIDATE_EMAIL)) respond(false, 'Invalid email.', [], 400, 'ERR_VALIDATION');
        $sets[]   = 'email = ?';
        $params[] = $em ?: null;
    }
    if (array_key_exists('username', $b)) {
        $un = s($b['username']);
        if (!$un) respond(false, 'username cannot be empty.', [], 400, 'ERR_VALIDATION');
        $chk = $db->prepare("SELECT id FROM crm_users WHERE username = ? AND id <> ? LIMIT 1");
        $chk->execute([$un, $id]);
        if ($chk->fetch()) respond(false, 'Username already taken.', [], 409, 'ERR_CONFLICT');
        $sets[]   = 'username = ?';
        $params[] = $un;
    }
    if (array_key_exists('role', $b)) {
        if (!in_array($b['role'], ['admin','staff'], true)) respond(false, 'role must be admin or staff.', [], 400, 'ERR_VALIDATION');
        $sets[]   = 'role = ?';
        $params[] = $b['role'];
    }

    if (empty($sets)) respond(false, 'No fields provided to update.', [], 400, 'ERR_VALIDATION');

    $params[] = $id;
    $db->prepare("UPDATE crm_users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
    respond(true, 'User updated.');
}

function admin_user_deactivate(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');
    if ($id === (int)$user['id']) respond(false, 'You cannot deactivate your own account.', [], 403, 'ERR_FORBIDDEN');

    $stmt = $db->prepare("SELECT id FROM crm_users WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) respond(false, 'User not found.', [], 404, 'ERR_NOT_FOUND');

    $makeActive = ($b['active'] ?? false) === true || $b['active'] === 'true' || $b['active'] === 1;

    if ($makeActive) {
        $db->prepare("UPDATE crm_users SET is_active = 1 WHERE id = ?")->execute([$id]);
        respond(true, 'User reactivated.');
    }

    $db->prepare("UPDATE crm_users SET is_active = 0, token_version = token_version + 1, refresh_token = NULL, refresh_token_expires_at = NULL WHERE id = ?")
       ->execute([$id]);
    respond(true, 'User deactivated.');
}

function admin_change_password(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

    $current = $b['current_password'] ?? '';
    $new     = $b['new_password']     ?? '';

    if (!$current || !$new) respond(false, 'current_password and new_password are required.', [], 400, 'ERR_VALIDATION');
    if (strlen($new) < 8)   respond(false, 'New password must be at least 8 characters.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT password_hash FROM crm_users WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$user['id']]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($current, $row['password_hash'])) {
        respond(false, 'Current password is incorrect.', [], 403, 'ERR_FORBIDDEN');
    }

    $db->prepare("UPDATE crm_users SET password_hash = ?, token_version = token_version + 1 WHERE id = ?")
       ->execute([password_hash($new, PASSWORD_DEFAULT), (int)$user['id']]);

    respond(true, 'Password changed.');
}

function admin_update_profile(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

    $sets   = [];
    $params = [];

    if (array_key_exists('full_name', $b)) {
        $fn = s($b['full_name']);
        if (!$fn) respond(false, 'full_name cannot be empty.', [], 400, 'ERR_VALIDATION');
        $sets[]   = 'full_name = ?';
        $params[] = $fn;
    }
    if (array_key_exists('email', $b)) {
        $em = strtolower(s($b['email']));
        if ($em && !filter_var($em, FILTER_VALIDATE_EMAIL)) respond(false, 'Invalid email.', [], 400, 'ERR_VALIDATION');
        $sets[]   = 'email = ?';
        $params[] = $em ?: null;
    }
    if (array_key_exists('username', $b)) {
        $un = s($b['username']);
        if (!$un) respond(false, 'username cannot be empty.', [], 400, 'ERR_VALIDATION');
        $chk = $db->prepare("SELECT id FROM crm_users WHERE username = ? AND id <> ? LIMIT 1");
        $chk->execute([$un, (int)$user['id']]);
        if ($chk->fetch()) respond(false, 'Username already taken.', [], 409, 'ERR_CONFLICT');
        $sets[]   = 'username = ?';
        $params[] = $un;
    }

    if (empty($sets)) respond(false, 'No fields provided to update.', [], 400, 'ERR_VALIDATION');

    $params[] = (int)$user['id'];
    $db->prepare("UPDATE crm_users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
    respond(true, 'Profile updated.');
}

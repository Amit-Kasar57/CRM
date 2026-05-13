<?php
/**
 * UserService.php
 * Handles CRM user management, profile updates, and password changes.
 */

/**
 * Handles profile update for the current user.
 * @return void
 */
function handleProfileUpdate(): void
{
    $db = getDB();
    $user = currentUser();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
        $fullName = trim($_POST['full_name'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $username = trim($_POST['username'] ?? '');
        
        $errors = [];
        if (!$fullName) $errors[] = 'Full name is required.';
        if (!$username) {
            $errors[] = 'Username is required.';
        } else {
            $check = $db->prepare("SELECT id FROM crm_users WHERE username=? AND id<>?");
            $check->execute([$username, $user['id']]);
            if ($check->fetch()) {
                $errors[] = 'Username already exists.';
            }
        }
        
        if (!$errors) {
            $db->prepare("UPDATE crm_users SET username=?, full_name=?, email=? WHERE id=?")->execute([$username, $fullName, $email, $user['id']]);
            // Refresh session
            $stmt = $db->prepare("SELECT * FROM crm_users WHERE id=?");
            $stmt->execute([$user['id']]);
            $_SESSION['crm_user'] = $stmt->fetch();
            setFlash('success', 'Profile updated.');
            header('Location: settings.php?tab=profile');
            exit;
        } else {
            foreach ($errors as $err) setFlash('error', $err);
        }
    }
}

/**
 * Handles password change for the current user.
 * @return void
 */
function handlePasswordChange(): void
{
    $db = getDB();
    $user = currentUser();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        $errors = [];
        if (!password_verify($current, $user['password_hash'])) {
            $errors[] = 'Current password is incorrect.';
        } elseif (strlen($new) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        } elseif ($new !== $confirm) {
            $errors[] = 'New passwords do not match.';
        }

        if (!$errors) {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $db->prepare("UPDATE crm_users SET password_hash=? WHERE id=?")->execute([$hash, $user['id']]);
            $stmt = $db->prepare("SELECT * FROM crm_users WHERE id=?");
            $stmt->execute([$user['id']]);
            $_SESSION['crm_user'] = $stmt->fetch();
            setFlash('success', 'Password changed successfully.');
            header('Location: settings.php?tab=password');
            exit;
        } else {
            foreach ($errors as $err) setFlash('error', $err);
        }
    }
}

/**
 * Handles CRM user management (add/delete) for admins.
 * @return void
 */
function handleUserManagement(): void
{
    $db = getDB();
    $currentUser = currentUser();
    if (($currentUser['role'] ?? '') !== 'admin') return;

    // Add User
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_user'])) {
        $uname = trim($_POST['new_username'] ?? '');
        $upass = $_POST['new_password_user'] ?? '';
        $uname_full = trim($_POST['new_full_name'] ?? '');
        $urole = $_POST['new_role'] ?? 'staff';

        if (!$uname || !$upass || !$uname_full) {
            setFlash('error', 'All fields required for new user.');
        } elseif (strlen($upass) < 8) {
            setFlash('error', 'Password must be at least 8 characters.');
        } else {
            $check = $db->prepare("SELECT id FROM crm_users WHERE username=?");
            $check->execute([$uname]);
            if ($check->fetch()) {
                setFlash('error', 'Username already exists.');
            } else {
                $db->prepare("INSERT INTO crm_users (username, password_hash, full_name, role) VALUES (?,?,?,?)")
                   ->execute([$uname, password_hash($upass, PASSWORD_DEFAULT), $uname_full, $urole]);
                setFlash('success', 'New user created.');
                header('Location: settings.php?tab=users');
                exit;
            }
        }
    }

    // Delete User
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
        $deleteUserId = (int)($_POST['delete_user_id'] ?? 0);
        if ($deleteUserId && $deleteUserId !== (int)$currentUser['id']) {
            $db->prepare("DELETE FROM crm_users WHERE id=?")->execute([$deleteUserId]);
            setFlash('success', 'User deleted.');
        } else {
            setFlash('error', 'Cannot delete your own account.');
        }
        header('Location: settings.php?tab=users');
        exit;
    }
}

/**
 * Fetches all CRM users.
 * @return array
 */
function getAllUsers(): array
{
    $db = getDB();
    return $db->query("SELECT id, username, full_name, email, role, is_active, last_login FROM crm_users ORDER BY id")->fetchAll();
}

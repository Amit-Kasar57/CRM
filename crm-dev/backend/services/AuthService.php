<?php
/**
 * AuthService.php
 * Handles all authentication-related logic.
 */

/**
 * Handles the login logic for the login page.
 * @return string Error message if login fails, or empty string.
 */
function handleLogin(): string
{
    if (isLoggedIn()) {
        header('Location: index.php');
        exit;
    }

    ensureDefaultAdminUser();

    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username && $password) {
            $db = getDB();
            $stmt = $db->prepare("SELECT * FROM crm_users WHERE username = ? AND is_active = 1");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password_hash'])) {
                $_SESSION['crm_user_id'] = $user['id'];
                $_SESSION['crm_user']    = $user;
                
                // Use a try-catch for activity logging or DB updates to ensure login still works
                try {
                    $db->prepare("UPDATE crm_users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
                } catch (Exception $e) {
                    error_log("Login update error: " . $e->getMessage());
                }

                header('Location: index.php');
                exit;
            } else {
                $error = 'Invalid username or password.';
            }
        } else {
            $error = 'Please enter both username and password.';
        }
    }
    return $error;
}

/**
 * Handles the logout logic.
 */
function handleLogout(): void
{
    session_destroy();
    header('Location: login.php');
    exit;
}

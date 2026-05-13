<?php
/**
 * Temporary Password Reset Script
 * This script resets the password for the 'exceladmin' user to 'Excelhearing#123*'
 * 
 * IMPORTANT: Delete this file immediately after use!
 */

require_once __DIR__ . '/backend/config.php';

try {
    $db = getDB();
    
    // New password
    $newPassword = 'Excelhearing#123*';
    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    
    // Update the exceladmin user
    $stmt = $db->prepare("UPDATE crm_users SET password_hash = ?, last_login = NULL WHERE username = 'exceladmin'");
    $stmt->execute([$passwordHash]);
    
    if ($stmt->rowCount() > 0) {
        echo "<div style='font-family:sans-serif; padding:40px; text-align:center;'>";
        echo "<h2 style='color: #0d9488;'>Password Reset Successful!</h2>";
        echo "<p>The password for <strong>exceladmin</strong> has been reset to: <code style='background:#eee; padding:2px 6px;'>Excelhearing#123*</code></p>";
        echo "<p style='color:red;'><strong>CRITICAL:</strong> Please delete this file (<code>reset_password.php</code>) from your server immediately for security.</p>";
        echo "<a href='frontend/login.php' style='display:inline-block; margin-top:20px; padding:10px 20px; background:#0d9488; color:white; text-decoration:none; border-radius:5px;'>Go to Login Page</a>";
        echo "</div>";
    } else {
        // List all users to help the user find the right one
        $allUsers = $db->query("SELECT id, username, full_name, role FROM crm_users")->fetchAll();
        
        echo "<div style='font-family:sans-serif; padding:40px;'>";
        echo "<h2 style='color: #dc2626;'>User 'exceladmin' Not Found</h2>";
        echo "<p>Here are the users currently in your database. Please choose one to reset:</p>";
        echo "<table border='1' cellpadding='10' style='border-collapse:collapse; width:100%; max-width:600px;'>";
        echo "<tr><th>ID</th><th>Username</th><th>Full Name</th><th>Role</th><th>Action</th></tr>";
        foreach ($allUsers as $u) {
            $resetUrl = "?reset_id=" . $u['id'];
            echo "<tr>";
            echo "<td>{$u['id']}</td>";
            echo "<td>" . htmlspecialchars($u['username']) . "</td>";
            echo "<td>" . htmlspecialchars($u['full_name']) . "</td>";
            echo "<td>" . htmlspecialchars($u['role']) . "</td>";
            echo "<td><a href='{$resetUrl}'>Reset Password</a></td>";
            echo "</tr>";
        }
        echo "</table>";
        
        // Handle reset by ID if requested
        if (isset($_GET['reset_id'])) {
            $resetId = (int)$_GET['reset_id'];
            $newPassword = 'Excelhearing#123*';
            $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upd = $db->prepare("UPDATE crm_users SET password_hash = ?, last_login = NULL WHERE id = ?");
            $upd->execute([$passwordHash, $resetId]);
            echo "<p style='color:green; font-weight:bold; margin-top:20px;'>SUCCESS: Password for User ID {$resetId} has been reset to <code>Excelhearing#123*</code>. Refresh the page to clear this view.</p>";
        }
        
        echo "</div>";
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}

<?php
/**
 * Session-auth helpers for the EarWax CRM Admin API.
 * Required by admin_api.php and all admin controller files.
 *
 * Depends on:
 *   - config.php   (getDB, session already started)
 *   - api_helpers.php  (respond)
 */

/**
 * Verify the current session and return the authenticated user row.
 * Calls respond(false, ..., 401) and exits if the session is missing or invalid.
 */
function admin_session_user(): array
{
    if (!isset($_SESSION['crm_user_id'])) {
        respond(false, 'Session expired. Please log in.', [], 401, 'ERR_AUTH');
    }

    $db   = getDB();
    $stmt = $db->prepare(
        "SELECT id, username, full_name, email, role, is_active
         FROM crm_users
         WHERE id = ? AND is_active = 1
         LIMIT 1"
    );
    $stmt->execute([(int)$_SESSION['crm_user_id']]);
    $user = $stmt->fetch();

    if (!$user) {
        respond(false, 'Session invalid.', [], 401, 'ERR_AUTH');
    }

    return $user;
}

/**
 * Abort with 403 if the authenticated user does not have the required role.
 */
function admin_require_role(array $user, string $role = 'admin'): void
{
    if (($user['role'] ?? '') !== $role) {
        respond(false, 'Admin role required.', [], 403, 'ERR_FORBIDDEN');
    }
}

/**
 * Write a row to activity_log using the admin user's full name as created_by.
 * Silently swallows errors — activity logging must never break a request.
 */
function admin_log(
    array  $user,
    string $action,
    string $description,
    ?int   $leadId        = null,
    ?int   $appointmentId = null
): void {
    try {
        $db   = getDB();
        $stmt = $db->prepare(
            "INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([$leadId, $appointmentId, $action, $description, $user['full_name']]);
    } catch (Throwable $e) {
        error_log('[AdminAPI] Activity log error: ' . $e->getMessage());
    }
}

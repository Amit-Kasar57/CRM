<?php
/**
 * EarWax CRM — Admin REST API
 * Session-authenticated endpoint for the browser-based admin UI.
 *
 * Usage:  POST/GET  /backend/admin_api.php?action=<action>
 * Auth:   PHP session (crm_user_id must be set — same session the frontend uses)
 *
 * No CORS headers — this API is same-origin only (admin UI on same domain).
 * No rate limiting — admin users are trusted, internal traffic only.
 * No API versioning param — internal contract, not public.
 *
 * Handler convention:
 *   Each controller file defines  admin_<action>(array $user): void
 *   The $user array is the authenticated user row from crm_users.
 */

define('CRM_API', true); // Suppress text/html Content-Type from config.php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/api_helpers.php';
require_once __DIR__ . '/includes/admin_helpers.php';

header('Content-Type: application/json; charset=utf-8', true);

// ── Session auth — every request (admin API has no public endpoints) ──────────
$adminUser = admin_session_user();

// ── Route map: action → controller class name (file under controllers/admin/) ─
$routes = [
    // Leads
    'leads'                     => 'AdminLeadController',
    'lead'                      => 'AdminLeadController',
    'lead_create'               => 'AdminLeadController',
    'lead_update'               => 'AdminLeadController',
    'lead_update_status'        => 'AdminLeadController',
    'lead_archive'              => 'AdminLeadController',
    'lead_delete'               => 'AdminLeadController',
    'lead_add_note'             => 'AdminLeadController',
    'lead_cancel_emails'        => 'AdminLeadController',
    'lead_cancel_sms'           => 'AdminLeadController',
    'lead_trigger_email'        => 'AdminLeadController',
    'lead_trigger_sms'          => 'AdminLeadController',
    'form_leads'                => 'AdminLeadController',
    'form_lead_archive'         => 'AdminLeadController',
    'form_lead_delete'          => 'AdminLeadController',
    // Appointments
    'appointments'              => 'AdminAppointmentController',
    'appointment'               => 'AdminAppointmentController',
    'appointment_create'        => 'AdminAppointmentController',
    'appointment_update'        => 'AdminAppointmentController',
    'appointment_update_status' => 'AdminAppointmentController',
    'appointment_archive'       => 'AdminAppointmentController',
    'appointment_delete'        => 'AdminAppointmentController',
    'appointment_cancel_emails' => 'AdminAppointmentController',
    'appointment_cancel_sms'    => 'AdminAppointmentController',
    'appointment_trigger_email' => 'AdminAppointmentController',
    'appointment_trigger_sms'   => 'AdminAppointmentController',
    // Shipping
    'shipping'                  => 'AdminAppointmentController',
    'shipping_update_status'    => 'AdminAppointmentController',
    'shipping_update_address'   => 'AdminAppointmentController',
    'shipping_archive'          => 'AdminAppointmentController',
    'shipping_delete'           => 'AdminAppointmentController',
    // Courses
    'courses'                   => 'AdminCourseController',
    'course_create'             => 'AdminCourseController',
    'course_update'             => 'AdminCourseController',
    'course_delete'             => 'AdminCourseController',
    'course_toggle'             => 'AdminCourseController',
    // Users
    'users'                     => 'AdminUserController',
    'me'                        => 'AdminUserController',
    'user_create'               => 'AdminUserController',
    'user_update'               => 'AdminUserController',
    'user_deactivate'           => 'AdminUserController',
    'change_password'           => 'AdminUserController',
    'update_profile'            => 'AdminUserController',
    // Stats & Reports
    'dashboard'                 => 'AdminStatsController',
    'reports'                   => 'AdminStatsController',
    'search'                    => 'AdminStatsController',
    // Email & SMS
    'email_logs'                => 'AdminEmailSmsController',
    'email_preview'             => 'AdminEmailSmsController',
    'email_queue_cancel'        => 'AdminEmailSmsController',
    'email_queue_clear'         => 'AdminEmailSmsController',
    'sms_logs'                  => 'AdminEmailSmsController',
    'sms_queue_cancel'          => 'AdminEmailSmsController',
    'sms_queue_clear'           => 'AdminEmailSmsController',
    'email_templates'           => 'AdminEmailSmsController',
    'email_template'            => 'AdminEmailSmsController',
    'email_template_save'       => 'AdminEmailSmsController',
    'email_template_delete'     => 'AdminEmailSmsController',
    'email_template_toggle'     => 'AdminEmailSmsController',
    'email_template_import'     => 'AdminEmailSmsController',
    'sms_templates'             => 'AdminEmailSmsController',
    'sms_template'              => 'AdminEmailSmsController',
    'sms_template_save'         => 'AdminEmailSmsController',
    'sms_template_delete'       => 'AdminEmailSmsController',
    'sms_template_toggle'       => 'AdminEmailSmsController',
    // Settings & Config
    'settings'                  => 'AdminSettingsController',
    'settings_save'             => 'AdminSettingsController',
    'email_config'              => 'AdminSettingsController',
    'email_config_save'         => 'AdminSettingsController',
    'email_test_send'           => 'AdminSettingsController',
    'sms_config'                => 'AdminSettingsController',
    'sms_config_save'           => 'AdminSettingsController',
    'sms_test_send'             => 'AdminSettingsController',
    // Export & Print
    'export'                    => 'AdminExportController',
    'print_labels'              => 'AdminExportController',
    'invoice_pdf'               => 'AdminExportController',
    // WooCommerce
    'woo_products'              => 'AdminWooController',
    'woo_sync'                  => 'AdminWooController',
];

// ── Dispatch ──────────────────────────────────────────────────────────────────
$action = trim($_GET['action'] ?? '');

if (!array_key_exists($action, $routes)) {
    respond(
        false,
        $action ? "Unknown action: {$action}" : 'No action specified.',
        [],
        404,
        'ERR_NOT_FOUND'
    );
}

try {
    require_once __DIR__ . '/controllers/admin/' . $routes[$action] . '.php';
    $handler = 'admin_' . $action;
    $handler($adminUser);
} catch (PDOException $e) {
    error_log('[AdminAPI] DB: ' . $e->getMessage());
    respond(false, 'Database error.', [], 500, 'ERR_DB');
} catch (Throwable $e) {
    error_log('[AdminAPI] Error: ' . $e->getMessage());
    respond(false, 'Server error.', [], 500, 'ERR_SERVER');
}

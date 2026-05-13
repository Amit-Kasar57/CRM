<?php
/**
 * EarWax CRM — Mobile REST API  (v1)
 * JWT-authenticated endpoint for React Native (and any mobile/web client).
 *
 * Usage:  POST/GET  https://yourcrm.com/crm/backend/mobile_api.php?action=<action>&v=1
 * Auth:   Authorization: Bearer <access_token>   (all routes except login & refresh)
 *
 * ───────────────────────── Auth ──────────────────────────────────────────────
 * POST  login                   username + password → access_token + refresh_token
 * POST  refresh                 refresh_token → new access_token + new refresh_token
 * POST  logout                  invalidate tokens; optional body: push_token
 * POST  change_password         current_password + new_password
 * GET   me                      current user profile
 * POST  update_profile          patch own full_name, email, username
 * ───────────────────────── Users (admin only) ─────────────────────────────────
 * GET   user_list               all CRM users
 * POST  user_create             username, password, full_name, role, email
 * POST  user_update             id + any of: username, full_name, email, role
 * POST  user_deactivate         id; active=true to reactivate
 * ───────────────────────── Dashboard / Stats ─────────────────────────────────
 * GET   dashboard               summary stats + upcoming appointments + recent leads
 * GET   stats                   revenue + breakdowns [admin]; params: date_from, date_to
 * ───────────────────────── Leads ─────────────────────────────────────────────
 * GET   leads                   paginated list; params: status, search, page, sort, dir
 * GET   lead                    single lead + appointments + activity  ?id=
 * POST  lead_create             create lead
 * POST  lead_update             patch lead fields  id + any editable fields
 * POST  lead_update_status      id, status
 * POST  lead_add_note           id, note
 * POST  lead_archive            id; archive=false to unarchive  [admin]
 * ───────────────────────── Appointments ──────────────────────────────────────
 * GET   appointments            paginated list; params: status, date_from, date_to, upcoming
 * GET   appointment             single appointment + activity  ?id=
 * POST  appointment_create      lead_id, appointment_date, course_id, …
 * POST  appointment_update      patch fields  id + any editable fields
 * POST  appointment_update_status  id, status
 * POST  appointment_archive     id; archive=false to unarchive  [admin]
 * ───────────────────────── Courses ───────────────────────────────────────────
 * GET   courses                 active course catalogue
 * ───────────────────────── Search ────────────────────────────────────────────
 * GET   search                  ?q=  (min 2 chars)
 * ───────────────────────── Push Notifications ────────────────────────────────
 * POST  register_device         push_token, platform (ios|android|web), device_name?
 * POST  unregister_device       push_token
 * ───────────────────────── Invoice ───────────────────────────────────────────
 * GET   invoice_pdf             ?id=<appointment_id>  → PDF download
 */

define('CRM_API', true); // Suppress text/html Content-Type from config.php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/api_helpers.php';

// ── CORS & content type ───────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8', true);
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ── DB migration ──────────────────────────────────────────────────────────────
(function () {
    try {
        $db = getDB();
        if (!has_col($db, 'crm_users', 'token_version')) {
            $db->exec("ALTER TABLE crm_users ADD COLUMN token_version INT NOT NULL DEFAULT 0");
        }
        if (!has_col($db, 'crm_users', 'refresh_token')) {
            $db->exec("ALTER TABLE crm_users ADD COLUMN refresh_token VARCHAR(64) DEFAULT NULL");
            $db->exec("ALTER TABLE crm_users ADD COLUMN refresh_token_expires_at DATETIME DEFAULT NULL");
        }
        if (!$db->query("SHOW TABLES LIKE 'device_tokens'")->rowCount()) {
            $db->exec("CREATE TABLE device_tokens (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                user_id      INT NOT NULL,
                platform     ENUM('ios','android','web') NOT NULL DEFAULT 'android',
                push_token   VARCHAR(255) NOT NULL,
                device_name  VARCHAR(100) DEFAULT NULL,
                created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_token (user_id, push_token),
                KEY idx_user_id (user_id)
            )");
        }
    } catch (Throwable $e) {
        error_log('[MobileAPI] Migration error: ' . $e->getMessage());
    }
})();

// ── Rate limiting (100 req / 60 s per IP) ────────────────────────────────────
(function () {
    $ip    = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $file  = sys_get_temp_dir() . '/mrl_' . md5($ip) . '.json';
    $limit = 100;
    $win   = 60;

    $rl = file_exists($file) ? (json_decode(file_get_contents($file), true) ?? []) : [];
    if (!isset($rl['ts']) || time() - $rl['ts'] >= $win) {
        $rl = ['ts' => time(), 'count' => 1];
    } else {
        $rl['count']++;
        if ($rl['count'] > $limit) {
            http_response_code(429);
            die(json_encode(['success' => false, 'message' => 'Rate limit exceeded. Try again shortly.',
                             'error_code' => 'ERR_RATE_LIMIT', 'data' => []]));
        }
    }
    file_put_contents($file, json_encode($rl));
})();

// ── API versioning ────────────────────────────────────────────────────────────
// Accepts ?v=1 or ?version=1. Defaults to v1 when omitted (backward compatible).
$apiVersion = (int)(sget('v') ?: sget('version') ?: '1');
if ($apiVersion !== 1) {
    respond(false, "API version {$apiVersion} is not supported. Use ?v=1.", [], 400, 'ERR_VERSION');
}

// ── Route map: action → controller file ──────────────────────────────────────
$routes = [
    // Auth
    'login'                     => 'AuthController',
    'me'                        => 'AuthController',
    'refresh'                   => 'AuthController',
    'logout'                    => 'AuthController',
    'change_password'           => 'AuthController',
    'update_profile'            => 'AuthController',
    // Leads
    'leads'                     => 'LeadController',
    'lead'                      => 'LeadController',
    'lead_create'               => 'LeadController',
    'lead_update'               => 'LeadController',
    'lead_update_status'        => 'LeadController',
    'lead_add_note'             => 'LeadController',
    'lead_archive'              => 'LeadController',
    // Appointments
    'appointments'              => 'AppointmentController',
    'appointment'               => 'AppointmentController',
    'appointment_create'        => 'AppointmentController',
    'appointment_update'        => 'AppointmentController',
    'appointment_update_status' => 'AppointmentController',
    'appointment_archive'       => 'AppointmentController',
    // Courses
    'courses'                   => 'CourseController',
    // Stats / Dashboard / Search
    'dashboard'                 => 'StatsController',
    'stats'                     => 'StatsController',
    'search'                    => 'StatsController',
    // Users (admin)
    'user_list'                 => 'UserController',
    'user_create'               => 'UserController',
    'user_update'               => 'UserController',
    'user_deactivate'           => 'UserController',
    // Push notifications
    'register_device'           => 'NotificationController',
    'unregister_device'         => 'NotificationController',
    // Invoice PDF
    'invoice_pdf'               => 'InvoiceController',
];

$action = sget('action');

if (!array_key_exists($action, $routes)) {
    respond(false, $action ? "Unknown action: {$action}" : 'No action specified.', [], 404, 'ERR_NOT_FOUND');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────
try {
    require_once __DIR__ . '/controllers/' . $routes[$action] . '.php';
    $handler = 'handle_' . $action;
    $handler();
} catch (PDOException $e) {
    error_log('[MobileAPI] DB error: ' . $e->getMessage());
    respond(false, 'Database error. Please try again.', [], 500, 'ERR_DB');
} catch (Throwable $e) {
    error_log('[MobileAPI] Error: ' . $e->getMessage());
    respond(false, 'Server error. Please try again.', [], 500, 'ERR_SERVER');
}

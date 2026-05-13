<?php
// ============================================
// CRM Configuration (SAMPLE)
// Copy this to config.php and edit for your environment
// ============================================

define('DB_HOST', 'localhost');
define('DB_NAME', 'your_database_name');
define('DB_USER', 'your_database_user');
define('DB_PASS', 'your_database_password');
define('DB_CHARSET', 'utf8mb4');

define('CRM_TITLE', 'Earwax Removal CRM');
define('CRM_VERSION', '1.0.0');
define('CURRENCY', '£');
define('TIMEZONE', 'Europe/London');
define('DEFAULT_ADMIN_USERNAME', 'admin');
define('DEFAULT_ADMIN_PASSWORD', 'password123');

date_default_timezone_set(TIMEZONE);

// Security headers — skip for api.php which sends its own Content-Type: application/json
if (!headers_sent() && !defined('CRM_API')) {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

session_start();

// ============================================
// ERROR LOGGING & PERFORMANCE SETTINGS
// ============================================
define('CRM_DEBUG', false); // Set to true for development

error_reporting(E_ALL);
ini_set('display_errors', CRM_DEBUG ? '1' : '0');
ini_set('display_startup_errors', CRM_DEBUG ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/logs/error.log');

// Create logs directory if it doesn't exist
if (!is_dir(__DIR__ . '/logs')) {
    @mkdir(__DIR__ . '/logs', 0755, true);
}

// Increase resource limits for large operations
ini_set('memory_limit', '512M');
ini_set('max_execution_time', 300);
ini_set('max_input_time', 300);
ini_set('post_max_size', '100M');
ini_set('upload_max_filesize', '50M');

// ============================================
// PDO DATABASE CONNECTION
// ============================================
function getDB(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 60,
        ];
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $pdo->exec("SET SESSION sql_mode = ''");
            try {
                $pdo->exec("SET time_zone = " . $pdo->quote(TIMEZONE));
            } catch (PDOException $tzErr) {
                $offset = (new DateTime('now', new DateTimeZone(TIMEZONE)))->format('P');
                try {
                    $pdo->exec("SET time_zone = " . $pdo->quote($offset));
                } catch (Throwable $ex) {
                    error_log('[getDB] Could not set MySQL session timezone: ' . $ex->getMessage());
                }
            }
        } catch (PDOException $e) {
            die('Database Connection Error');
        }
    }
    return $pdo;
}

// ... (Other functions has_col, isLoggedIn, requireLogin, currentUser, ensureDefaultAdminUser, etc. follow the same logic as config.php) ...

// ============================================
// BREVO SMTP SETTINGS
// ============================================
define('USE_BREVO_SMTP', false);
define('BREVO_SMTP_HOST', 'smtp-relay.brevo.com');
define('BREVO_SMTP_PORT', 587);
define('BREVO_SMTP_USER', 'your_brevo_user');
define('BREVO_SMTP_PASS', 'your_brevo_password');
define('BREVO_SMTP_SECURE', 'tls');

// ============================================
// BREVO SMS API SETTINGS
// ============================================
define('BREVO_SMS_API_KEY', 'your_brevo_api_key');
define('BREVO_SMS_SENDER', 'YourSender');

// ============================================
// MOBILE API — JWT SETTINGS
// ============================================
define('MOBILE_JWT_SECRET',  'change-this-to-a-secure-random-string');
define('MOBILE_ACCESS_TTL',  3600);
define('MOBILE_REFRESH_TTL', 86400 * 30);

// ============================================
// MOBILE API — PUSH NOTIFICATIONS (Expo)
// ============================================
define('EXPO_PUSH_URL',      'https://exp.host/--/api/v2/push/send');
define('EXPO_ACCESS_TOKEN',  '');

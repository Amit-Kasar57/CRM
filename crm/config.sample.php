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

// ... rest of the file ...

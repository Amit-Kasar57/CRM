<?php
// ── Email configuration ────────────────────────────────────────────────────────
// config.php (and its BREVO_* constants) must be loaded before this file.
// All values fall back gracefully if config.php wasn't loaded first.
return [
    // Sender defaults (overridden per-template in email_templates table)
    'sender_name' => 'Excel Hearing',
    'sender_email' => 'info@excelhearing.co.uk',

    'timezone' => defined('TIMEZONE') ? TIMEZONE : 'UTC',
    'batch_limit' => 50,

    // SMTP — mirrors the BREVO_* constants so config lives in one place
    'smtp_host' => defined('BREVO_SMTP_HOST') ? BREVO_SMTP_HOST : '',
    'smtp_port' => defined('BREVO_SMTP_PORT') ? (int) BREVO_SMTP_PORT : 587,
    'smtp_user' => defined('BREVO_SMTP_USER') ? BREVO_SMTP_USER : '',
    'smtp_pass' => defined('BREVO_SMTP_PASS') ? BREVO_SMTP_PASS : '',
    'smtp_secure' => defined('BREVO_SMTP_SECURE') ? BREVO_SMTP_SECURE : 'tls',
    'smtp_enabled' => defined('USE_BREVO_SMTP') ? USE_BREVO_SMTP : false,

    // Retry delays in minutes (attempt 1 → retry_1, attempt 2 → retry_2, attempt 3 → retry_3)
    // attempt 4+ → permanent failure
    'retry_1' => 5,
    'retry_2' => 30,
    'retry_3' => 120,
];

<?php
/**
 * Admin settings read handlers: settings, email_config, sms_config
 */

function admin_settings(array $user): void
{
    admin_require_role($user);
    $db = getDB();

    $rows     = $db->query("SELECT setting_key, setting_value FROM crm_settings ORDER BY setting_key ASC")->fetchAll();
    $settings = [];
    foreach ($rows as $r) {
        $settings[$r['setting_key']] = $r['setting_value'];
    }

    respond(true, 'OK', ['settings' => $settings]);
}

function admin_email_config(array $user): void
{
    admin_require_role($user);
    $db = getDB();

    $keys = ['smtp_host','smtp_port','smtp_user','smtp_pass','smtp_secure',
             'smtp_from','smtp_from_name','sender_email','sender_name'];

    $rows   = $db->prepare("SELECT setting_key, setting_value FROM crm_settings WHERE setting_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
    $rows->execute($keys);
    $config = [];
    foreach ($rows->fetchAll() as $r) {
        $config[$r['setting_key']] = $r['setting_value'];
    }

    // Mask password
    if (!empty($config['smtp_pass'])) {
        $config['smtp_pass'] = str_repeat('*', min(8, strlen($config['smtp_pass'])));
    }

    respond(true, 'OK', ['config' => $config]);
}

function admin_sms_config(array $user): void
{
    admin_require_role($user);
    $db = getDB();

    $keys = ['brevo_api_key','sms_from','sms_sender'];
    $rows = $db->prepare("SELECT setting_key, setting_value FROM crm_settings WHERE setting_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
    $rows->execute($keys);
    $config = [];
    foreach ($rows->fetchAll() as $r) {
        $config[$r['setting_key']] = $r['setting_value'];
    }

    // Mask API key — show only last 6 chars
    if (!empty($config['brevo_api_key'])) {
        $key = $config['brevo_api_key'];
        $config['brevo_api_key'] = str_repeat('*', max(0, strlen($key) - 6)) . substr($key, -6);
    }

    respond(true, 'OK', ['config' => $config]);
}

// ── Mutations ─────────────────────────────────────────────────────────────────

function admin_settings_save(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db   = getDB();
    $b    = body();
    $saved = 0;

    foreach ($b as $key => $value) {
        $key = preg_replace('/[^a-zA-Z0-9_]/', '', $key);
        if (!$key) continue;
        $db->prepare("INSERT INTO crm_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
           ->execute([$key, (string)$value]);
        $saved++;
    }

    respond(true, 'Settings saved.', ['saved' => $saved]);
}

function admin_email_config_save(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $fields = ['smtp_host','smtp_port','smtp_user','smtp_pass','smtp_secure','smtp_from','smtp_from_name'];
    $saved  = 0;
    foreach ($fields as $field) {
        if (!array_key_exists($field, $b)) continue;
        if ($field === 'smtp_pass' && preg_match('/^\*+$/', $b[$field])) continue;
        $db->prepare("INSERT INTO crm_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
           ->execute([$field, (string)$b[$field]]);
        $saved++;
    }

    respond(true, 'Email config saved.', ['saved' => $saved]);
}

function admin_email_test_send(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $b       = body();
    $toEmail = s($b['to_email'] ?? '');
    if (!$toEmail || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        respond(false, 'A valid to_email is required.', [], 400, 'ERR_VALIDATION');
    }

    try {
        require_once __DIR__ . '/../../includes/mailer.php';
        $result = send_email($toEmail, 'Test Email — EarWax CRM', '<p>This is a test email from the EarWax CRM admin panel.</p>', 'EarWax CRM');
        if ($result) {
            respond(true, 'Test email sent.', ['sent' => true]);
        } else {
            respond(false, 'Mailer returned false. Check SMTP settings.', [], 500, 'ERR_SERVER');
        }
    } catch (Throwable $e) {
        error_log('[AdminAPI] email_test_send: ' . $e->getMessage());
        respond(false, 'Failed: ' . $e->getMessage(), [], 500, 'ERR_SERVER');
    }
}

function admin_sms_config_save(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $fields = ['brevo_api_key','sms_from','sms_sender'];
    $saved  = 0;
    foreach ($fields as $field) {
        if (!array_key_exists($field, $b)) continue;
        if ($field === 'brevo_api_key' && preg_match('/^\*+/', $b[$field])) continue;
        $db->prepare("INSERT INTO crm_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
           ->execute([$field, (string)$b[$field]]);
        $saved++;
    }

    respond(true, 'SMS config saved.', ['saved' => $saved]);
}

function admin_sms_test_send(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $b       = body();
    $toPhone = s($b['to_phone'] ?? '');
    if (!$toPhone) respond(false, 'to_phone is required.', [], 400, 'ERR_VALIDATION');

    try {
        require_once __DIR__ . '/../../modules/sms/SmsService.php';
        require_once __DIR__ . '/../../modules/sms/helpers.php';
        $smsSvc = new SmsService();
        if (!$smsSvc->isConfigured()) respond(false, 'Brevo SMS API key is not configured.', [], 500, 'ERR_SERVER');
        $phone  = formatPhoneE164($toPhone);
        $result = $smsSvc->send($phone, 'Test SMS from EarWax CRM admin.', 'ExHearing');
        if ($result['success']) {
            respond(true, 'Test SMS sent.', ['sent' => true]);
        } else {
            respond(false, 'SMS failed: ' . ($result['error'] ?? 'unknown'), [], 500, 'ERR_SERVER');
        }
    } catch (Throwable $e) {
        error_log('[AdminAPI] sms_test_send: ' . $e->getMessage());
        respond(false, 'Failed: ' . $e->getMessage(), [], 500, 'ERR_SERVER');
    }
}

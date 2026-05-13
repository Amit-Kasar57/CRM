<?php
/**
 * SettingsService.php
 * Handles system-wide settings: API keys, backups, and invoice templates.
 */

require_once __DIR__ . '/../includes/backup.php';

/**
 * Handles API key generation and revocation.
 * @return void
 */
function handleApiKeyManagement(): void
{
    $user = currentUser();
    if (($user['role'] ?? '') !== 'admin') return;

    $cfg_file = __DIR__ . '/../.crm_api_config.php'; // backend/.crm_api_config.php — same file api.php reads

    $api_cfg = [];
    if (file_exists($cfg_file)) {
        $c = include $cfg_file;
        if (is_array($c)) $api_cfg = $c;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['generate_api_key'])) {
            $new_key = 'crm_' . bin2hex(random_bytes(24));
            $api_cfg['crm_api_key'] = $new_key;
            $php = "<?php\nreturn " . var_export($api_cfg, true) . ";\n";
            file_put_contents($cfg_file, $php);
            setFlash('success', 'New API key generated. Copy it now and paste into the WordPress plugin settings.');
            header('Location: settings.php?tab=api');
            exit;
        }

        if (isset($_POST['revoke_api_key'])) {
            $api_cfg['crm_api_key'] = '';
            $php = "<?php\nreturn " . var_export($api_cfg, true) . ";\n";
            file_put_contents($cfg_file, $php);
            setFlash('success', 'API key revoked.');
            header('Location: settings.php?tab=api');
            exit;
        }
    }
}

/**
 * Gets current API configuration.
 * @return array
 */
function getApiConfig(): array
{
    $cfg_file = __DIR__ . '/../.crm_api_config.php';
    if (file_exists($cfg_file)) {
        $c = include $cfg_file;
        return is_array($c) ? $c : [];
    }
    return [];
}

/**
 * Handles database backup actions.
 * @return void
 */
function handleBackupActions(): void
{
    $user = currentUser();
    if (($user['role'] ?? '') !== 'admin') return;

    $db = getDB();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Save settings
        if (isset($_POST['save_backup_settings'])) {
            $bcfg = loadBackupConfig();
            $bcfg['frequency']   = in_array($_POST['backup_frequency'] ?? '', ['manual','daily','weekly'])
                                    ? $_POST['backup_frequency'] : 'manual';
            $bcfg['day_of_week'] = max(0, min(6, (int)($_POST['backup_day'] ?? 0)));
            $bcfg['hour']        = max(0, min(23, (int)($_POST['backup_hour'] ?? 2)));
            $bcfg['keep']        = max(0, min(100, (int)($_POST['backup_keep'] ?? 10)));
            $bcfg['email_to']    = filter_var(trim($_POST['backup_email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: '';
            if (empty($bcfg['cron_token'])) {
                $bcfg['cron_token'] = bin2hex(random_bytes(16));
            }
            saveBackupConfig($bcfg);
            setFlash('success', 'Backup settings saved.');
            header('Location: settings.php?tab=backup');
            exit;
        }

        // Run now
        if (isset($_POST['run_backup_now'])) {
            $result = runBackup($db);
            if ($result['ok']) {
                setFlash('success', 'Backup created.');
            } else {
                setFlash('error', 'Backup failed: ' . $result['error']);
            }
            header('Location: settings.php?tab=backup');
            exit;
        }

        // Delete
        if (isset($_POST['delete_backup'])) {
            $fn  = basename($_POST['backup_file'] ?? '');
            $dir = backupDir();
            if ($fn && preg_match('/^crm_backup_[\d_-]+\.sql\.gz$/', $fn)) {
                @unlink($dir . '/' . $fn);
                setFlash('success', 'Backup deleted.');
            }
            header('Location: settings.php?tab=backup');
            exit;
        }

        // Regenerate token
        if (isset($_POST['regenerate_cron_token'])) {
            $bcfg = loadBackupConfig();
            $bcfg['cron_token'] = bin2hex(random_bytes(16));
            saveBackupConfig($bcfg);
            setFlash('success', 'Cron token regenerated.');
            header('Location: settings.php?tab=backup');
            exit;
        }
    }

    // Download
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['tab'] ?? '') === 'backup' && isset($_GET['download'])) {
        $fn  = basename($_GET['download']);
        $dir = backupDir();
        $fp  = $dir . '/' . $fn;
        if ($fn && preg_match('/^crm_backup_[\d_-]+\.sql\.gz$/', $fn) && file_exists($fp)) {
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . $fn . '"');
            header('Content-Length: ' . filesize($fp));
            header('Cache-Control: no-store');
            readfile($fp);
            exit;
        }
    }
}

/**
 * Handles invoice template management.
 * @return void
 */
function handleInvoiceTemplateManagement(): void
{
    $user = currentUser();
    if (($user['role'] ?? '') !== 'admin') return;

    $db = getDB();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_invoice_template'])) {
        $b64 = $_POST['invoice_template_b64'] ?? '';
        if ($b64 !== '') {
            $decoded = base64_decode($b64, true);
            $tplHtml = ($decoded !== false) ? $decoded : '';
        } else {
            $tplHtml = $_POST['invoice_template_html'] ?? '';
        }
        

        $db->prepare("INSERT INTO crm_settings(setting_key,setting_value) VALUES(?,?)
                      ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
           ->execute(['invoice_template_html', $tplHtml]);
           
        setFlash('success', 'Invoice template saved.');
        header('Location: settings.php?tab=invoice');
        exit;
    }
}

/**
 * Gets a specific setting.
 * @param string $key
 * @param string $default
 * @return string
 */
function getSetting(string $key, string $default = ''): string
{
    $db = getDB();
    try {
        $s = $db->prepare("SELECT setting_value FROM crm_settings WHERE setting_key=? LIMIT 1");
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return ($v !== false && $v !== null) ? (string)$v : $default;
    } catch (Throwable $e) { return $default; }
}

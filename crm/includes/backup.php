<?php
// ── Backup helper — shared by settings.php and backup_run.php ────────────────

function backupConfigFile(): string
{
    return dirname(__DIR__) . '/.crm_backup_config.php';
}

function backupDir(): string
{
    return dirname(__DIR__) . '/backups';
}

function loadBackupConfig(): array
{
    $f = backupConfigFile();
    if (file_exists($f)) {
        $c = include $f;
        if (is_array($c)) return $c;
    }
    return [
        'frequency'   => 'manual',  // manual | daily | weekly
        'day_of_week' => 0,          // 0=Sun … 6=Sat (weekly only)
        'hour'        => 2,          // 0-23
        'keep'        => 10,         // max backups to retain (0 = unlimited)
        'email_to'    => '',         // email backup file to this address
        'cron_token'  => '',
        'last_run'    => null,
    ];
}

function saveBackupConfig(array $cfg): void
{
    $php = "<?php\nreturn " . var_export($cfg, true) . ";\n";
    file_put_contents(backupConfigFile(), $php);
}

function listBackups(): array
{
    $dir = backupDir();
    if (!is_dir($dir)) return [];
    $files = glob($dir . '/crm_backup_*.sql.gz') ?: [];
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a));
    return $files;
}

// ── Core SQL dump generator (pure PHP/PDO, no mysqldump dependency) ───────────
function generateSqlDump(PDO $db): string
{
    $nl  = "\n";
    $out = "-- CRM Database Backup{$nl}";
    $out .= "-- Generated : " . date('Y-m-d H:i:s') . $nl;
    $out .= "-- Server    : " . DB_HOST . "  /  " . DB_NAME . $nl;
    $out .= str_repeat('-', 60) . $nl . $nl;
    $out .= "SET FOREIGN_KEY_CHECKS = 0;{$nl}";
    $out .= "SET SQL_MODE = '';{$nl}{$nl}";

    $tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        $out .= "-- Table: `{$table}`{$nl}";
        $out .= "DROP TABLE IF EXISTS `{$table}`;{$nl}";

        $row = $db->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
        $out .= $row[1] . ";{$nl}{$nl}";

        // Dump rows in batches of 200
        $total = (int) $db->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        if ($total === 0) {
            $out .= $nl;
            continue;
        }

        $offset = 0;
        $batch  = 200;
        $colsDone = false;
        $colLine  = '';

        while ($offset < $total) {
            $rows = $db->query("SELECT * FROM `{$table}` LIMIT {$batch} OFFSET {$offset}")->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) break;

            if (!$colsDone) {
                $cols    = array_keys($rows[0]);
                $colLine = 'INSERT INTO `' . $table . '` (`' . implode('`, `', $cols) . '`) VALUES';
                $colsDone = true;
            }

            $out .= $colLine . $nl;
            $valueRows = [];
            foreach ($rows as $r) {
                $vals = array_map(function ($v) use ($db) {
                    return $v === null ? 'NULL' : $db->quote((string)$v);
                }, $r);
                $valueRows[] = '(' . implode(', ', $vals) . ')';
            }
            $out .= implode(",{$nl}", $valueRows) . ";{$nl}";
            $offset += $batch;
        }
        $out .= $nl;
    }

    $out .= "SET FOREIGN_KEY_CHECKS = 1;{$nl}";
    return $out;
}

// ── Run a backup and save it to the backups directory ─────────────────────────
// Returns ['ok' => true, 'file' => '...', 'size' => 12345]
//      or ['ok' => false, 'error' => '...']
function runBackup(PDO $db): array
{
    $dir = backupDir();
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        return ['ok' => false, 'error' => 'Cannot create backups directory.'];
    }

    // .htaccess guard
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        file_put_contents($ht, "Deny from all\n");
    }

    $filename = 'crm_backup_' . date('Y-m-d_H-i-s') . '.sql.gz';
    $path     = $dir . '/' . $filename;

    try {
        $sql       = generateSqlDump($db);
        $compressed = gzencode($sql, 6);
        if ($compressed === false) {
            return ['ok' => false, 'error' => 'gzencode() failed — zlib extension may be missing.'];
        }
        if (file_put_contents($path, $compressed) === false) {
            return ['ok' => false, 'error' => 'Could not write backup file.'];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }

    // Enforce retention limit
    $cfg = loadBackupConfig();
    applyRetention((int)($cfg['keep'] ?? 10));

    // Update last_run
    $cfg['last_run'] = date('Y-m-d H:i:s');
    saveBackupConfig($cfg);

    // Optionally email the backup
    if (!empty($cfg['email_to']) && filter_var($cfg['email_to'], FILTER_VALIDATE_EMAIL)) {
        emailBackup($path, $filename, $cfg['email_to']);
    }

    return ['ok' => true, 'file' => $filename, 'size' => filesize($path)];
}

// ── Delete oldest backups exceeding the keep limit ────────────────────────────
function applyRetention(int $keep): void
{
    if ($keep <= 0) return;
    $files = listBackups(); // newest first
    foreach (array_slice($files, $keep) as $old) {
        @unlink($old);
    }
}

// ── Email backup file to an address ──────────────────────────────────────────
function emailBackup(string $filePath, string $filename, string $to): void
{
    try {
        require_once dirname(__DIR__) . '/includes/PHPMailer/Exception.php';
        require_once dirname(__DIR__) . '/includes/PHPMailer/SMTP.php';
        require_once dirname(__DIR__) . '/includes/PHPMailer/PHPMailer.php';

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        if (defined('USE_BREVO_SMTP') && USE_BREVO_SMTP) {
            $mail->isSMTP();
            $mail->Host       = BREVO_SMTP_HOST;
            $mail->SMTPAuth   = true;
            $mail->Username   = BREVO_SMTP_USER;
            $mail->Password   = BREVO_SMTP_PASS;
            $mail->SMTPSecure = BREVO_SMTP_SECURE;
            $mail->Port       = BREVO_SMTP_PORT;
        }
        $mail->setFrom('noreply@excelhearing.co.uk', 'Excel Hearing CRM');
        $mail->addAddress($to);
        $mail->Subject = 'CRM Database Backup — ' . date('d F, Y');
        $mail->Body    = 'Automated CRM database backup is attached.';
        $mail->addAttachment($filePath, $filename);
        $mail->send();
    } catch (Throwable $e) {
        error_log('[backup] email failed: ' . $e->getMessage());
    }
}

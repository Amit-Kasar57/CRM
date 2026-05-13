<?php
// ── Database Backup Runner ─────────────────────────────────────────────────
// Called by:
//   Hostinger cron  → wget -qO- "https://yourdomain.com/crm/backup_run.php?cron=TOKEN"
//   CLI             → php backup_run.php
//   Settings page   → POST (internal)

$isCli  = php_sapi_name() === 'cli';
$isCron = isset($_GET['cron']);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/backup.php';

// ── Auth ──────────────────────────────────────────────────────────────────────
if ($isCron) {
    $token = trim($_GET['cron'] ?? '');
    $cfg   = loadBackupConfig();
    if (!$token || $token !== ($cfg['cron_token'] ?? '')) {
        http_response_code(403);
        exit('Forbidden: invalid token');
    }
} elseif (!$isCli) {
    require_once __DIR__ . '/includes/layout.php';
    requireLogin();
    if ((currentUser()['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Forbidden');
    }
}

// ── Run ───────────────────────────────────────────────────────────────────────
$db     = getDB();
$result = runBackup($db);

if ($isCli) {
    echo $result['ok']
        ? "Backup OK: {$result['file']} (" . number_format($result['size']) . " bytes)\n"
        : "Backup FAILED: {$result['error']}\n";
    exit($result['ok'] ? 0 : 1);
}

if ($isCron) {
    // Silent for wget-based cron; log the result
    if (!$result['ok']) {
        error_log('[backup_run] Backup failed: ' . $result['error']);
    }
    exit;
}

// Browser / settings trigger — redirect back with flash
if ($result['ok']) {
    setFlash('success', 'Backup created: ' . $result['file'] . ' (' . round($result['size'] / 1024, 1) . ' KB)');
} else {
    setFlash('error', 'Backup failed: ' . $result['error']);
}
header('Location: settings.php?tab=backup');
exit;

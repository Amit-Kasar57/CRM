<?php
// ── Bootstrap ─────────────────────────────────────────────────────────────────
$isCli  = php_sapi_name() === 'cli';
$isCron = isset($_GET['cron']);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/sms/helpers.php';
require_once __DIR__ . '/modules/sms/SmsService.php';
require_once __DIR__ . '/modules/sms/SmsTemplateService.php';
require_once __DIR__ . '/modules/sms/SmsQueueService.php';
require_once __DIR__ . '/includes/sms_trigger.php';

if (!$isCli && !$isCron) {
    require_once __DIR__ . '/includes/layout.php';
    requireLogin();
    $u = currentUser();
    if (($u['role'] ?? '') !== 'admin') {
        header('Location: sms_templates.php'); exit;
    }
}

$db       = getDB();
$queueSvc = new SmsQueueService($db);
$smsSvc   = new SmsService();

$log    = [];
$sent   = 0;
$failed = 0;

$nowStr = date('Y-m-d H:i:s');

// ── Recover stuck 'processing' rows (crashed worker guard) ────────────────────
$queueSvc->recoverStuck();

// ── Fetch pending items ───────────────────────────────────────────────────────
$batchLimit = 50;
$pending    = $queueSvc->getPending($batchLimit);

// ── Process each item ─────────────────────────────────────────────────────────
foreach ($pending as $item) {
    // Atomic claim — prevents double-send when two cron processes overlap
    if (!$queueSvc->claimForProcessing((int)$item['id'])) {
        continue;
    }

    $attempts = (int)$item['attempts'] + 1;
    $phone    = $item['phone_number'];
    $message  = $item['rendered_message'];
    $sender   = $item['sender_name'];

    $result = $smsSvc->send($phone, $message, $sender);

    // ── JSON audit log ────────────────────────────────────────────────────────
    $logDir = __DIR__ . '/logs';
    if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
    @file_put_contents(
        $logDir . '/sms.log',
        json_encode([
            'time'       => $nowStr,
            'queue_id'   => $item['id'],
            'recipient'  => $phone,
            'attempt'    => $attempts,
            'status'     => $result['success'] ? 'sent' : ($attempts >= 3 ? 'failed' : 'retry'),
            'message_id' => $result['message_id'] ?? '',
            'error'      => $result['success'] ? null : $result['error'],
        ], JSON_UNESCAPED_UNICODE) . "\n",
        FILE_APPEND | LOCK_EX
    );

    if ($result['success']) {
        $queueSvc->markSent((int)$item['id'], $result['message_id'], $attempts);
        $sent++;
        $log[] = ['type' => 'sent', 'msg' => "Sent to {$item['recipient_name']} <{$phone}> — {$item['event_key']}"];
    } else {
        $queueSvc->markFailed((int)$item['id'], $result['error'], $attempts);
        $failed++;
        $log[] = ['type' => 'failed', 'msg' => "FAILED (attempt {$attempts}): {$phone} — {$result['error']}"];

        if ($attempts === 1) {
            error_log('[sms_process] Send failure for ' . $phone . ': ' . $result['error']);
        }
    }
}

// ── AJAX response (Run Now button) ────────────────────────────────────────────
if (!$isCli && isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    echo json_encode(['sent' => $sent, 'failed' => $failed, 'log' => $log]);
    exit;
}

// ── CLI / URL cron: silent exit ───────────────────────────────────────────────
if ($isCli || $isCron) {
    if ($isCli) {
        echo "SMS Processor — {$nowStr}\n";
        echo "Sent: {$sent} | Failed: {$failed}\n\n";
        foreach ($log as $e) echo '  [' . strtoupper($e['type']) . '] ' . $e['msg'] . "\n";
    }
    exit(0);
}

// ── Browser output ────────────────────────────────────────────────────────────
require_once __DIR__ . '/includes/layout.php';
renderHeader('SMS Processor', 'sms-automation');
?>
<style>
.result-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(100px,1fr));gap:12px;margin-bottom:16px}
.result-stat{text-align:center;padding:14px;border-radius:10px}
.result-stat .num{font-size:32px;font-weight:700;line-height:1}
.result-stat .lbl{font-size:12px;margin-top:4px}
.log-entry{display:flex;align-items:flex-start;gap:10px;padding:8px 12px;border-radius:8px;margin-bottom:6px;font-size:13px}
.log-entry.sent{background:#f0fdf4}
.log-entry.failed{background:#fef2f2}
.log-badge{font-size:10px;font-weight:700;padding:2px 7px;border-radius:5px;text-transform:uppercase;white-space:nowrap}
.log-badge.sent{background:#dcfce7;color:#166534}
.log-badge.failed{background:#fee2e2;color:#991b1b}
</style>
<div class="card">
  <div class="card-header">
    <span class="card-title">SMS Processor — <?= date('d F, Y g:i A') ?></span>
    <a href="sms_templates.php" class="btn btn-secondary btn-sm">← Back to SMS</a>
  </div>
  <div class="result-grid">
    <div class="result-stat" style="background:#f0fdf4;border:1px solid #bbf7d0">
      <div class="num" style="color:#166534"><?= $sent ?></div>
      <div class="lbl" style="color:#166534">Sent</div>
    </div>
    <div class="result-stat" style="background:#fef2f2;border:1px solid #fecaca">
      <div class="num" style="color:#991b1b"><?= $failed ?></div>
      <div class="lbl" style="color:#991b1b">Failed</div>
    </div>
    <div class="result-stat" style="background:var(--bg);border:1px solid var(--border)">
      <div class="num" style="color:var(--muted)"><?= count($pending) ?></div>
      <div class="lbl" style="color:var(--muted)">Processed</div>
    </div>
  </div>
  <?php if (empty($log)): ?>
    <div style="text-align:center;padding:32px;color:var(--muted)">
      <div style="font-size:40px;margin-bottom:12px">✓</div>
      <strong>Nothing to process.</strong><br>
      <span style="font-size:13px">No pending SMS in the queue.</span>
    </div>
  <?php else: ?>
    <div style="max-height:480px;overflow-y:auto">
      <?php foreach ($log as $entry): ?>
        <div class="log-entry <?= $entry['type'] ?>">
          <span class="log-badge <?= $entry['type'] ?>"><?= $entry['type'] ?></span>
          <span><?= htmlspecialchars($entry['msg']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <div style="margin-top:20px;padding-top:16px;border-top:1px solid var(--border);display:flex;gap:10px">
    <a href="sms_process.php" class="btn btn-primary">Run Again</a>
    <a href="sms_templates.php" class="btn btn-secondary">Back to SMS</a>
  </div>
</div>
<?php renderFooter(); ?>

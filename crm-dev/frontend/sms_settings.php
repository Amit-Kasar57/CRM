<?php
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
require_once '../backend/modules/sms/SmsService.php';
requireLogin();

$db          = getDB();
$currentUser = currentUser();
$isAdmin     = ($currentUser['role'] ?? '') === 'admin';

if (!$isAdmin) {
    header('Location: sms_templates.php'); exit;
}

$smsSvc = new SmsService();

// ── Helpers: crm_settings table ───────────────────────────────────────────────
function sms_ensure_settings_table(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS `crm_settings` (
        `setting_key`   VARCHAR(100) NOT NULL PRIMARY KEY,
        `setting_value` TEXT         NOT NULL DEFAULT '',
        `updated_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function sms_get_setting(PDO $db, string $key, string $default = ''): string
{
    sms_ensure_settings_table($db);
    try {
        $row = $db->prepare("SELECT setting_value FROM crm_settings WHERE setting_key = ? LIMIT 1");
        $row->execute([$key]);
        $val = $row->fetchColumn();
        return ($val !== false && $val !== '') ? $val : $default;
    } catch (Throwable $e) {
        return $default;
    }
}

function sms_save_setting(PDO $db, string $key, string $value): void
{
    sms_ensure_settings_table($db);
    $db->prepare("INSERT INTO crm_settings (setting_key, setting_value)
                  VALUES (?, ?)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()")
       ->execute([$key, $value]);
}

// ── Save phone settings ───────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_phone_settings'])) {
    $raw = trim($_POST['sms_default_country_code'] ?? '');
    // Normalise: ensure it starts with +
    $raw = preg_replace('/[^\d+]/', '', $raw);
    if ($raw !== '' && substr($raw, 0, 1) !== '+') {
        $raw = '+' . $raw;
    }
    if ($raw !== '') {
        sms_save_setting($db, 'sms_default_country_code', $raw);
        setFlash('success', 'Default country code saved: ' . $raw);
    } else {
        setFlash('danger', 'Invalid country code. Enter a value like +44 or +1.');
    }
    header('Location: sms_settings.php#phone-settings');
    exit;
}

// Load current default country code for display
$currentDefaultCode = sms_get_setting($db, 'sms_default_country_code', '+44');

// ── Test SMS ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_test'])) {
    $testPhone = trim($_POST['test_phone'] ?? '');
    $testMsg   = trim($_POST['test_message'] ?? '');
    if ($testPhone && $testMsg) {
        require_once '../backend/modules/sms/helpers.php';
        $e164 = formatPhoneE164($testPhone, $currentDefaultCode);
        $result = $smsSvc->send($e164, $testMsg);
        if ($result['success']) {
            setFlash('success', 'Test SMS sent to ' . htmlspecialchars($e164) . '. Brevo Message ID: ' . htmlspecialchars($result['message_id']));
        } else {
            setFlash('danger', 'Test SMS failed: ' . htmlspecialchars($result['error']));
        }
    } else {
        setFlash('danger', 'Phone number and message are required.');
    }
    header('Location: sms_settings.php');
    exit;
}

$pageFlash = getFlash();
renderHeader('SMS Configuration Settings', 'sms-automation');
?>

<div style="margin-bottom:16px">
  <a href="sms_templates.php" class="btn btn-outline-secondary btn-sm" style="display:inline-flex;align-items:center;gap:6px;background:white;border:1px solid var(--border)">
    ← Back to SMS Automation
  </a>
</div>

<?php if ($pageFlash): ?>
<div style="padding:11px 16px;border-radius:8px;margin-bottom:16px;font-size:13px;
  background:<?= $pageFlash['type']==='success' ? '#f0fdf4' : '#fef2f2' ?>;
  color:<?= $pageFlash['type']==='success' ? '#166534' : '#991b1b' ?>;
  border:1px solid <?= $pageFlash['type']==='success' ? '#bbf7d0' : '#fecaca' ?>">
  <?= htmlspecialchars($pageFlash['message']) ?>
</div>
<?php endif; ?>

<!-- Brevo SMS API Status -->
<div class="card" style="background:white">
  <div class="card-header"><span class="card-title">Brevo SMS API Configuration</span></div>
  <div style="padding:4px 0 8px">
    <?php if ($smsSvc->isConfigured()): ?>
      <div style="padding:10px 14px;border-radius:8px;font-size:13px;background:#d1fae5;color:#065f46;border:1px solid #6ee7b7;margin-bottom:8px">
        ✓ Brevo API key is configured. SMS sending is enabled.
      </div>
    <?php else: ?>
      <div style="padding:10px 14px;border-radius:8px;font-size:13px;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;margin-bottom:8px">
        ⚠ Brevo API key is not configured. Add <code>BREVO_SMS_API_KEY</code> to <code>config.php</code>.
      </div>
    <?php endif; ?>
    <p style="font-size:13px;color:var(--slate);margin:8px 0 0">
      Get your key from <strong>Brevo → Settings → API Keys</strong> with <em>Transactional SMS</em> permission, then add to <code>config.php</code>:
    </p>
<pre style="background:#f8fafc;border:1px solid var(--border);border-radius:6px;padding:12px;font-size:12px;margin-top:8px;overflow-x:auto">define('BREVO_SMS_API_KEY', 'xkeysib-...');  // REST API key (NOT the SMTP key)
define('BREVO_SMS_SENDER',  'ExcelHear');    // Max 11 chars, alphanumeric</pre>
    <p style="font-size:12px;color:var(--muted);margin-top:8px">
      Note: the Brevo SMS API key is different from the SMTP key used for email. UK recipients must have opted in to receive SMS.
    </p>
  </div>
</div>

<!-- Phone Number Settings -->
<div class="card" id="phone-settings" style="background:white;margin-top:20px">
  <div class="card-header"><span class="card-title">Phone Number Settings</span></div>
  <form method="POST" style="padding:4px 0 8px">
    <div style="max-width:360px">
      <label style="font-size:12px;font-weight:600;color:var(--slate);display:block;margin-bottom:4px">
        Default Country Code
      </label>
      <div style="display:flex;gap:8px;align-items:center">
        <input type="text" name="sms_default_country_code"
               value="<?= clean($currentDefaultCode) ?>"
               placeholder="+44"
               maxlength="8"
               style="padding:7px 12px;border:1px solid var(--border);border-radius:8px;font-size:14px;width:120px;font-weight:600">
        <button type="submit" name="save_phone_settings" value="1" class="btn btn-primary btn-sm">Save</button>
      </div>
      <p style="font-size:12px;color:var(--muted);margin-top:8px;line-height:1.6">
        Applied when queuing SMS for any lead or appointment. Rules:
      </p>
      <ul style="font-size:12px;color:var(--muted);margin:4px 0 0;padding-left:18px;line-height:1.8">
        <li>Number already has a country code (e.g. <code>+447123456789</code>) → used as-is</li>
        <li>Number starts with <code>0</code> (e.g. <code>07123456789</code>) → <code>0</code> is replaced with the default code</li>
        <li>Plain number with no prefix (e.g. <code>7123456789</code>) → default code is prepended</li>
      </ul>
    </div>
  </form>
</div>

<!-- Test SMS -->
<div class="card" id="test" style="background:white;margin-top:20px">
  <div class="card-header"><span class="card-title">Send Test SMS</span></div>
  <form method="POST" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding:4px 0 8px">
    <div>
      <label style="font-size:12px;font-weight:600;color:var(--slate);display:block;margin-bottom:4px">Phone Number</label>
      <input type="text" name="test_phone" required placeholder="<?= clean($currentDefaultCode) ?>7123456789"
        style="padding:7px 12px;border:1px solid var(--border);border-radius:8px;font-size:13px;width:240px">
    </div>
    <div>
      <label style="font-size:12px;font-weight:600;color:var(--slate);display:block;margin-bottom:4px">Message</label>
      <input type="text" name="test_message" value="Test SMS from Excel Hearing CRM"
        style="padding:7px 12px;border:1px solid var(--border);border-radius:8px;font-size:13px;width:320px">
    </div>
    <button type="submit" name="send_test" value="1" class="btn btn-primary"
      <?= !$smsSvc->isConfigured() ? 'disabled title="Configure API key first"' : '' ?>>
      Send Test
    </button>
  </form>
  <p style="font-size:12px;color:var(--muted);margin-top:4px">
    Any format accepted: <code><?= clean($currentDefaultCode) ?>7123456789</code> · <code>07123456789</code> · <code>7123456789</code>.
    The default country code above is applied automatically.
    Use this to verify Brevo credentials before relying on automation rules.
  </p>
</div>

<!-- Cron setup info -->
<div class="card" style="margin-top:20px;background:white">
  <div class="card-header"><span class="card-title">Automation Setup</span></div>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;padding:4px 0">
    <div>
      <p style="font-size:13px;color:var(--slate);line-height:1.7;margin-bottom:12px">
        The SMS processor scans for appointments matching your template conditions and sends scheduled SMS.
        Click below to run it now (identical to the cron job), or set up the cron job to run it automatically every 2 minutes.
      </p>
      <button type="button" class="btn btn-primary" id="run-btn" onclick="runProcessor()">
        ▶ Run Processor Now
      </button>
      <div id="processor-result" style="margin-top:14px"></div>
    </div>
    <div style="background:var(--bg);border:1px solid var(--border);border-radius:10px;padding:16px">
      <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:var(--muted);margin-bottom:10px">
        Cron Job Setup (Hostinger / cPanel)</div>

      <!-- Method 1: URL Cron -->
      <div style="margin-bottom:14px">
        <div style="font-size:12px;font-weight:700;color:var(--navy);margin-bottom:4px">
          ✅ Method 1 — URL Cron (Recommended for Hostinger)
        </div>
        <div style="font-size:11px;color:var(--slate);margin-bottom:6px;line-height:1.5">
          Go to <strong>Hostinger hPanel → Advanced → Cron Jobs</strong>, then add:
        </div>
        <div style="margin-bottom:4px">
          <span style="font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase">Schedule</span><br>
          <code style="font-size:11px;background:var(--navy);color:#e2e8f0;padding:4px 10px;border-radius:6px;display:inline-block;margin-top:3px">
            */2 * * * *
          </code>
          <span style="font-size:11px;color:var(--muted);margin-left:6px">(every 2 minutes)</span>
        </div>
        <div style="margin-top:6px">
          <span style="font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase">Command</span><br>
          <code style="font-size:11px;background:var(--navy);color:#e2e8f0;padding:6px 10px;border-radius:6px;display:block;margin-top:3px;word-break:break-all;line-height:1.6">
            /usr/bin/wget -q -O /dev/null "https://<?= htmlspecialchars($_SERVER['HTTP_HOST'] ?? 'yourdomain.com') ?>/crm/sms_process.php?cron=1" &
          </code>
        </div>
      </div>

      <!-- Method 2: PHP CLI cron -->
      <div style="border-top:1px solid var(--border);padding-top:12px;margin-top:4px">
        <div style="font-size:12px;font-weight:700;color:var(--navy);margin-bottom:4px">
          Method 2 — PHP CLI (SSH / VPS only)
        </div>
        <code style="font-size:11px;background:var(--navy);color:#e2e8f0;padding:6px 10px;border-radius:6px;display:block;word-break:break-all;line-height:1.6">
          */2 * * * * php <?= htmlspecialchars(realpath(__DIR__) . '/sms_process.php') ?>
        </code>
      </div>

      <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px;font-size:11px;color:#92400e;margin-top:12px">
        <strong>Why every 2 minutes (vs hourly for email)?</strong> SMS is a real-time channel — customers expect a confirmation within seconds, not an hour later.
      </div>

    </div>
  </div>

  <!-- Last cron run status -->
  <div style="border-top:1px solid var(--border);padding-top:10px;margin-top:16px">
    <div style="font-size:11px;color:var(--muted)">
      Last cron run:
      <?php
        $lastRun = null;
        try {
          $lr = $db->query("
            SELECT DATE_FORMAT(
              CONVERT_TZ(MAX(sent_at), @@session.time_zone, 'Europe/London'),
              '%d %b %Y, %H:%i'
            ) AS last
            FROM sms_queue WHERE status='sent'
          ")->fetch();
          $lastRun = $lr['last'] ?? null;
          if (!$lastRun) {
            $lr2 = $db->query("SELECT MAX(sent_at) as last FROM sms_queue WHERE status='sent'")->fetch();
            if (!empty($lr2['last'])) {
              $lastRun = date('d F, Y g:i A', strtotime($lr2['last']));
            }
          }
        } catch (Throwable $e) {
          try {
            $lr2 = $db->query("SELECT MAX(sent_at) as last FROM sms_queue WHERE status='sent'")->fetch();
            if (!empty($lr2['last'])) {
              $lastRun = date('d F, Y g:i A', strtotime($lr2['last']));
            }
          } catch (Throwable $e2) {}
        }
      ?>
      <?php if ($lastRun): ?>
        <strong style="color:var(--success)"><?= htmlspecialchars($lastRun) ?></strong>
      <?php else: ?>
        <strong style="color:var(--muted)">No SMS sent yet</strong>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
function runProcessor() {
  var btn    = document.getElementById('run-btn');
  var result = document.getElementById('processor-result');
  btn.disabled    = true;
  btn.textContent = '⏳ Running...';
  result.innerHTML = '';

  fetch('sms_process.php?ajax=1', {
    method: 'POST',
    headers: { 'X-Requested-With': 'XMLHttpRequest' }
  })
  .then(function(r) { return r.json(); })
  .then(function(data) {
    btn.disabled    = false;
    btn.textContent = '▶ Run Processor Now';

    var ok     = data.failed === 0;
    var color  = ok ? '#f0fdf4' : '#fef2f2';
    var border = ok ? '#bbf7d0' : '#fecaca';
    var html   = '<div style="background:' + color + ';border:1px solid ' + border + ';border-radius:10px;padding:14px 16px">';
    html += '<div style="display:flex;gap:20px;margin-bottom:' + (data.log && data.log.length ? '10px' : '0') + '">';
    html += '<span style="font-size:13px;font-weight:700;color:#1d4ed8">Sent: ' + data.sent + '</span>';
    if (data.failed > 0)
      html += '<span style="font-size:13px;font-weight:700;color:#991b1b">Failed: ' + data.failed + '</span>';
    html += '</div>';

    if (data.log && data.log.length) {
      data.log.forEach(function(e) {
        var bg = e.type==='sent' ? '#dcfce7' : '#fee2e2';
        var tc = e.type==='sent' ? '#166534' : '#991b1b';
        html += '<div style="font-size:12px;padding:3px 8px;border-radius:4px;margin-bottom:3px;background:' + bg + ';color:' + tc + '">'
              + '<strong>' + e.type.toUpperCase() + '</strong> ' + e.msg + '</div>';
      });
    } else {
      html += '<div style="font-size:13px;color:#64748b">Nothing to process — no SMS pending in the queue.</div>';
    }
    html += '</div>';
    result.innerHTML = html;
  })
  .catch(function(err) {
    btn.disabled    = false;
    btn.textContent = '▶ Run Processor Now';
    result.innerHTML = '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:12px;font-size:13px;color:#991b1b">Error contacting processor: ' + err.message + '</div>';
  });
}
</script>

<?php renderFooter(); ?>

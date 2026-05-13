<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();

// ── KPI stats ─────────────────────────────────────────────────────────────────
$totalLeads   = $db->query("SELECT COUNT(*) FROM leads WHERE archived IS NULL OR archived = 0")->fetchColumn();
$enrolled     = $db->query("SELECT COUNT(*) FROM leads WHERE status = 'enrolled'")->fetchColumn();
$totalRevenue = $db->query("SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded')")->fetchColumn();
$schedules    = $db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date >= CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();
$todayCount   = $db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();
$monthRevenue = $db->query("SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded') AND MONTH(payment_date)=MONTH(NOW()) AND YEAR(payment_date)=YEAR(NOW())")->fetchColumn();

// ── Email automation stats ────────────────────────────────────────────────────
$emailStats = ['pending' => 0, 'sent' => 0, 'failed' => 0, 'last_run' => null];
try {
    $row = $db->query("
        SELECT
          COUNT(CASE WHEN status='pending' THEN 1 END) AS pending,
          COUNT(CASE WHEN status='sent'    THEN 1 END) AS sent,
          COUNT(CASE WHEN status='failed'  THEN 1 END) AS failed,
          MAX(sent_at) AS last_run
        FROM email_queue
    ")->fetch();
    if ($row) {
        $emailStats['pending'] = (int)$row['pending'];
        $emailStats['sent']    = (int)$row['sent'];
        $emailStats['failed']  = (int)$row['failed'];
        if (!empty($row['last_run'])) {
            $emailStats['last_run'] = date('d M Y, g:i A', strtotime($row['last_run']));
        }
    }
} catch (Throwable $e) {}

// ── SMS automation stats ──────────────────────────────────────────────────────
$smsStats = ['pending' => 0, 'sent' => 0, 'failed' => 0, 'last_run' => null];
try {
    $row = $db->query("
        SELECT
          COUNT(CASE WHEN status='pending' THEN 1 END) AS pending,
          COUNT(CASE WHEN status='sent'    THEN 1 END) AS sent,
          COUNT(CASE WHEN status='failed'  THEN 1 END) AS failed,
          MAX(sent_at) AS last_run
        FROM sms_queue
    ")->fetch();
    if ($row) {
        $smsStats['pending'] = (int)$row['pending'];
        $smsStats['sent']    = (int)$row['sent'];
        $smsStats['failed']  = (int)$row['failed'];
        if (!empty($row['last_run'])) {
            $smsStats['last_run'] = date('d M Y, g:i A', strtotime($row['last_run']));
        }
    }
} catch (Throwable $e) {}

// ── Recent Leads — ordered by actual creation time, newest first ──────────────
$recentLeads = $db->query("
    SELECT * FROM leads
    WHERE archived IS NULL OR archived = 0
    ORDER BY created_at DESC, id DESC
    LIMIT 8
")->fetchAll();

// ── Email automation history (last 10 sent) ───────────────────────────────────
$emailHistory = [];
try {
    $emailHistory = $db->query("
        SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
               q.triggered_status, q.rule_name, q.template_title_snapshot,
               q.sent_at, q.body_html
        FROM   email_queue q
        WHERE  q.status = 'sent'
        ORDER  BY q.sent_at DESC
        LIMIT  10
    ")->fetchAll();
} catch (Throwable $e) {}

// ── SMS automation history (last 10 sent) ─────────────────────────────────────
$smsHistory = [];
try {
    $smsHistory = $db->query("
        SELECT q.id, q.recipient_name, q.phone_number, q.rendered_message,
               q.triggered_status, q.rule_name, q.template_name_snapshot,
               q.sent_at
        FROM   sms_queue q
        WHERE  q.status = 'sent'
        ORDER  BY q.sent_at DESC
        LIMIT  10
    ")->fetchAll();
} catch (Throwable $e) {}

renderHeader('Dashboard', 'dashboard');
?>

<!-- Stats: Total Leads | Enrolled | Total Revenue | Schedules -->
<div class="stats-grid" style="margin-bottom:24px">
  <div class="stat-card teal">
    <div class="stat-label">Total Leads</div>
    <div class="stat-value"><?= $totalLeads ?></div>
    <div class="stat-sub">All time</div>
  </div>
  <div class="stat-card blue">
    <div class="stat-label">Enrolled</div>
    <div class="stat-value"><?= $enrolled ?></div>
    <div class="stat-sub">Active students</div>
  </div>
  <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
  <div class="stat-card green">
    <div class="stat-label">Total Revenue</div>
    <div class="stat-value" style="font-size:22px"><?= formatMoney($totalRevenue) ?></div>
    <div class="stat-sub"><?= formatMoney($monthRevenue) ?> this month</div>
  </div>
  <?php endif; ?>
  <div class="stat-card orange">
    <div class="stat-label">Schedules</div>
    <div class="stat-value"><?= $schedules ?></div>
    <div class="stat-sub"><?= $todayCount ?> today</div>
  </div>
</div>

<!-- Email & SMS Automation Summary -->
<div class="card" style="margin-bottom:24px">
  <div class="card-header">
    <span class="card-title">Email &amp; SMS Automation</span>
    <div style="display:flex;gap:8px">
      <a href="email_templates.php" class="btn btn-secondary btn-sm">Email</a>
      <a href="sms_templates.php"   class="btn btn-secondary btn-sm">SMS</a>
    </div>
  </div>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:0;border:1px solid var(--border);border-radius:10px;overflow:hidden">

    <!-- Email column -->
    <div style="padding:16px 20px;border-right:1px solid var(--border)">
      <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:var(--muted);margin-bottom:12px">
        ✉ Email
      </div>
      <div style="display:flex;flex-direction:column;gap:8px">
        <div style="display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:13px;color:var(--slate)">Sent</span>
          <span style="font-size:15px;font-weight:700;color:#16a34a"><?= number_format($emailStats['sent']) ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:13px;color:var(--slate)">Pending in Queue</span>
          <span style="font-size:15px;font-weight:700;color:#d97706"><?= number_format($emailStats['pending']) ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:13px;color:var(--slate)">Failed</span>
          <span style="font-size:15px;font-weight:700;color:<?= $emailStats['failed'] > 0 ? '#dc2626' : 'var(--muted)' ?>"><?= number_format($emailStats['failed']) ?></span>
        </div>
        <div style="border-top:1px solid var(--border);padding-top:8px;margin-top:2px;display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:12px;color:var(--muted)">Last sent</span>
          <span style="font-size:12px;color:var(--slate);font-weight:500"><?= $emailStats['last_run'] ? htmlspecialchars($emailStats['last_run']) : '—' ?></span>
        </div>
      </div>
    </div>

    <!-- SMS column -->
    <div style="padding:16px 20px">
      <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.07em;color:var(--muted);margin-bottom:12px">
        💬 SMS
      </div>
      <div style="display:flex;flex-direction:column;gap:8px">
        <div style="display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:13px;color:var(--slate)">Sent</span>
          <span style="font-size:15px;font-weight:700;color:#16a34a"><?= number_format($smsStats['sent']) ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:13px;color:var(--slate)">Pending in Queue</span>
          <span style="font-size:15px;font-weight:700;color:#d97706"><?= number_format($smsStats['pending']) ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:13px;color:var(--slate)">Failed</span>
          <span style="font-size:15px;font-weight:700;color:<?= $smsStats['failed'] > 0 ? '#dc2626' : 'var(--muted)' ?>"><?= number_format($smsStats['failed']) ?></span>
        </div>
        <div style="border-top:1px solid var(--border);padding-top:8px;margin-top:2px;display:flex;justify-content:space-between;align-items:center">
          <span style="font-size:12px;color:var(--muted)">Last sent</span>
          <span style="font-size:12px;color:var(--slate);font-weight:500"><?= $smsStats['last_run'] ? htmlspecialchars($smsStats['last_run']) : '—' ?></span>
        </div>
      </div>
    </div>

  </div>
</div>

<div class="dash-grid">

  <!-- Recent Leads — newest first -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Recent Leads</span>
      <a href="leads.php" class="btn btn-secondary btn-sm">View All</a>
    </div>
    <?php if ($recentLeads): ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>Name</th><th>Preferred Name</th><th>Status</th><th>Added</th></tr>
        </thead>
        <tbody>
          <?php foreach ($recentLeads as $lead):
            $createdTs = strtotime($lead['created_at'] ?: $lead['lead_date']);
            $isNew = (time() - $createdTs) < 86400;
          ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:7px">
                <a href="lead_view.php?id=<?= $lead['id'] ?>" style="color:var(--teal);text-decoration:none;font-weight:600">
                  <?= clean($lead['first_name'] . ' ' . $lead['last_name']) ?>
                </a>
                <?php if ($isNew): ?>
                <span style="font-size:11px;font-weight:600;background:#dcfce7;color:#15803d;padding:1px 7px;border-radius:20px;border:1px solid #bbf7d0">New</span>
                <?php endif; ?>
              </div>
              <small style="color:var(--muted)"><?= clean($lead['email']) ?></small>
            </td>
            <td style="font-size:13px"><?= clean($lead['preferred_name'] ?: '—') ?></td>
            <td><?= statusBadge($lead['status']) ?></td>
            <td style="color:var(--muted);font-size:12px;white-space:nowrap">
              <?= $lead['created_at'] ? date('d M Y', strtotime($lead['created_at'])) : formatDate($lead['lead_date']) ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?>
    <div class="empty-state"><div class="icon">👥</div><h3>No leads yet</h3>
      <p><a href="lead_add.php" style="color:var(--teal)">Add your first lead</a></p></div>
    <?php endif; ?>
  </div>

  <!-- Automation History -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Automation History</span>
      <div style="display:flex;gap:6px">
        <a href="email_logs.php" class="btn btn-secondary btn-sm">Email Logs</a>
        <a href="sms_logs.php"   class="btn btn-secondary btn-sm">SMS Logs</a>
      </div>
    </div>

    <!-- Tabs -->
    <div style="display:flex;gap:0;border-bottom:2px solid var(--border);margin-bottom:0">
      <button id="tab-email" onclick="switchTab('email')"
        style="padding:9px 18px;font-size:13px;font-weight:600;border:none;background:none;cursor:pointer;border-bottom:2px solid var(--teal);margin-bottom:-2px;color:var(--teal)">
        ✉ Email
      </button>
      <button id="tab-sms" onclick="switchTab('sms')"
        style="padding:9px 18px;font-size:13px;font-weight:600;border:none;background:none;cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-2px;color:var(--muted)">
        💬 SMS
      </button>
    </div>

    <!-- Email history -->
    <div id="panel-email">
      <?php if ($emailHistory): ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Recipient</th><th>Rule / Template</th><th>Sent At</th><th style="width:36px"></th></tr>
          </thead>
          <tbody>
            <?php foreach ($emailHistory as $eq): ?>
            <tr>
              <td>
                <div style="font-weight:500;font-size:13px"><?= clean($eq['recipient_name'] ?: '—') ?></div>
                <small style="color:var(--muted)"><?= clean($eq['recipient_email'] ?: '') ?></small>
              </td>
              <td>
                <div style="font-size:13px;color:var(--navy)"><?= clean($eq['subject'] ?: '—') ?></div>
                <?php if (!empty($eq['rule_name']) || !empty($eq['template_title_snapshot'])): ?>
                <small style="color:var(--muted)"><?= clean($eq['rule_name'] ?: $eq['template_title_snapshot']) ?></small>
                <?php endif; ?>
                <?php if (!empty($eq['triggered_status'])): ?>
                <br><span style="font-size:11px;background:#e0f2fe;color:#0369a1;padding:1px 6px;border-radius:10px"><?= clean(ucfirst($eq['triggered_status'])) ?></span>
                <?php endif; ?>
              </td>
              <td style="font-size:12px;color:var(--muted);white-space:nowrap"><?= $eq['sent_at'] ? date('d M Y, g:i A', strtotime($eq['sent_at'])) : '—' ?></td>
              <td style="text-align:center">
                <?php if (!empty($eq['body_html'])): ?>
                <button onclick="previewEmail(<?= $eq['id'] ?>)"
                  title="Preview email"
                  style="background:none;border:none;cursor:pointer;color:var(--teal);padding:4px;font-size:16px;line-height:1">
                  👁
                </button>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
      <div class="empty-state" style="padding:32px 16px">
        <div class="icon">✉</div><h3>No emails sent yet</h3>
      </div>
      <?php endif; ?>
    </div>

    <!-- SMS history -->
    <div id="panel-sms" style="display:none">
      <?php if ($smsHistory): ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Recipient</th><th>Rule / Template</th><th>Sent At</th><th style="width:36px"></th></tr>
          </thead>
          <tbody>
            <?php foreach ($smsHistory as $sq): ?>
            <tr>
              <td>
                <div style="font-weight:500;font-size:13px"><?= clean($sq['recipient_name'] ?: '—') ?></div>
                <small style="color:var(--muted)"><?= clean($sq['phone_number'] ?: '') ?></small>
              </td>
              <td>
                <div style="font-size:13px;color:var(--navy)"><?= clean($sq['template_name_snapshot'] ?: '—') ?></div>
                <?php if (!empty($sq['rule_name'])): ?>
                <small style="color:var(--muted)"><?= clean($sq['rule_name']) ?></small>
                <?php endif; ?>
                <?php if (!empty($sq['triggered_status'])): ?>
                <br><span style="font-size:11px;background:#e0f2fe;color:#0369a1;padding:1px 6px;border-radius:10px"><?= clean(ucfirst($sq['triggered_status'])) ?></span>
                <?php endif; ?>
              </td>
              <td style="font-size:12px;color:var(--muted);white-space:nowrap"><?= $sq['sent_at'] ? date('d M Y, g:i A', strtotime($sq['sent_at'])) : '—' ?></td>
              <td style="text-align:center">
                <?php if (!empty($sq['rendered_message'])): ?>
                <button onclick="previewSms(<?= $sq['id'] ?>)"
                  title="Preview SMS"
                  style="background:none;border:none;cursor:pointer;color:var(--teal);padding:4px;font-size:16px;line-height:1">
                  👁
                </button>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
      <div class="empty-state" style="padding:32px 16px">
        <div class="icon">💬</div><h3>No SMS sent yet</h3>
      </div>
      <?php endif; ?>
    </div>
  </div>

</div>

<!-- Preview modal -->
<div id="preview-modal" style="display:none;position:fixed;inset:0;z-index:1000;background:rgba(0,0,0,0.45);align-items:center;justify-content:center;padding:16px">
  <div style="background:#fff;border-radius:14px;max-width:680px;width:100%;max-height:85vh;display:flex;flex-direction:column;box-shadow:0 20px 60px rgba(0,0,0,0.3)">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--border)">
      <span id="preview-title" style="font-weight:700;font-size:15px;color:var(--navy)"></span>
      <button onclick="closePreview()" style="background:none;border:none;cursor:pointer;font-size:20px;color:var(--muted);line-height:1;padding:0 4px">&times;</button>
    </div>
    <div id="preview-body" style="overflow-y:auto;padding:20px;flex:1;font-size:13px;line-height:1.7"></div>
  </div>
</div>

<!-- Embed history data for JS preview -->
<script>
var emailData = <?= json_encode(array_column($emailHistory, null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
var smsData   = <?= json_encode(array_column($smsHistory,  null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP) ?>;

function switchTab(tab) {
  var isEmail = tab === 'email';
  document.getElementById('panel-email').style.display = isEmail ? '' : 'none';
  document.getElementById('panel-sms').style.display   = isEmail ? 'none' : '';

  var btnEmail = document.getElementById('tab-email');
  var btnSms   = document.getElementById('tab-sms');
  btnEmail.style.borderBottomColor = isEmail ? 'var(--teal)' : 'transparent';
  btnEmail.style.color = isEmail ? 'var(--teal)' : 'var(--muted)';
  btnSms.style.borderBottomColor   = isEmail ? 'transparent' : 'var(--teal)';
  btnSms.style.color   = isEmail ? 'var(--muted)' : 'var(--teal)';
}

function previewEmail(id) {
  var d = emailData[id];
  if (!d) return;
  document.getElementById('preview-title').textContent = d.subject || 'Email Preview';
  document.getElementById('preview-body').innerHTML =
    '<div style="background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:10px 14px;margin-bottom:14px;font-size:12px">' +
    '<strong>To:</strong> ' + esc(d.recipient_name) + ' &lt;' + esc(d.recipient_email) + '&gt;' +
    (d.triggered_status ? ' &nbsp;|&nbsp; <strong>Status:</strong> ' + esc(d.triggered_status) : '') +
    (d.sent_at ? ' &nbsp;|&nbsp; <strong>Sent:</strong> ' + esc(d.sent_at) : '') +
    '</div>' +
    '<div style="border:1px solid var(--border);border-radius:8px;padding:16px;background:#fff">' +
      (d.body_html || '') +
    '</div>';
  openModal();
}

function previewSms(id) {
  var d = smsData[id];
  if (!d) return;
  document.getElementById('preview-title').textContent = 'SMS Preview — ' + (d.template_name_snapshot || 'Message');
  document.getElementById('preview-body').innerHTML =
    '<div style="background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:10px 14px;margin-bottom:16px;font-size:12px">' +
    '<strong>To:</strong> ' + esc(d.recipient_name) + ' ' + esc(d.phone_number) +
    (d.triggered_status ? ' &nbsp;|&nbsp; <strong>Status:</strong> ' + esc(d.triggered_status) : '') +
    (d.sent_at ? ' &nbsp;|&nbsp; <strong>Sent:</strong> ' + esc(d.sent_at) : '') +
    '</div>' +
    '<div style="background:#e8f5e9;border:1px solid #a5d6a7;border-radius:14px;border-bottom-left-radius:4px;padding:14px 18px;max-width:380px;font-size:14px;line-height:1.6;white-space:pre-wrap;color:#1b5e20">' +
      esc(d.rendered_message || '') +
    '</div>';
  openModal();
}

function esc(s) {
  if (!s) return '';
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

function openModal() {
  var m = document.getElementById('preview-modal');
  m.style.display = 'flex';
  document.body.style.overflow = 'hidden';
}

function closePreview() {
  document.getElementById('preview-modal').style.display = 'none';
  document.body.style.overflow = '';
}

// Close on backdrop click
document.getElementById('preview-modal').addEventListener('click', function(e) {
  if (e.target === this) closePreview();
});

// Close on Escape
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') closePreview();
});
</script>

<?php renderFooter(); ?>

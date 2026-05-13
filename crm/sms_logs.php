<?php
require_once 'config.php';
require_once 'includes/layout.php';
require_once 'includes/brevo_api.php';
requireLogin();

$db          = getDB();
$currentUser = currentUser();
$isAdmin     = ($currentUser['role'] ?? '') === 'admin';

// ── AJAX: preview pending SMS ─────────────────────────────────────────────────
if (isset($_GET['preview'])) {
    $qId = (int)($_GET['preview'] ?? 0);
    header('Content-Type: application/json');
    if ($qId > 0) {
        try {
            $ps = $db->prepare("
                SELECT rendered_message, recipient_name, phone_number,
                       COALESCE(t.name, '') AS template_name
                FROM sms_queue q
                LEFT JOIN sms_templates t ON t.id = q.template_id
                WHERE q.id = ?
            ");
            $ps->execute([$qId]);
            $pr = $ps->fetch();
            echo json_encode($pr ?: ['rendered_message' => '', 'recipient_name' => '', 'phone_number' => '', 'template_name' => '']);
        } catch (Throwable $e) {
            echo json_encode(['rendered_message' => '', 'recipient_name' => '', 'phone_number' => '', 'template_name' => '']);
        }
    } else {
        echo json_encode(['rendered_message' => '', 'recipient_name' => '', 'phone_number' => '', 'template_name' => '']);
    }
    exit;
}

// ── AJAX: cancel pending SMS ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_queue_item']) && $isAdmin) {
    $queueId   = (int)($_POST['queue_id'] ?? 0);
    $cancelled = 0;
    if ($queueId > 0) {
        $stmt = $db->prepare("DELETE FROM sms_queue WHERE id = ? AND status = 'pending'");
        $stmt->execute([$queueId]);
        $cancelled = $stmt->rowCount();
    }
    if (!empty($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'cancelled' => $cancelled]);
        exit;
    }
    header('Location: sms_logs.php?tab=pending');
    exit;
}

$tab = $_GET['tab'] ?? 'brevo';

// ── Brevo tab: fetch SMS events from Brevo API ────────────────────────────────
$brevoRows  = [];
$brevoError = '';
$brevoLimit = 100;
$brevoPage  = max(0, (int)($_GET['bpage'] ?? 0));

$phoneFilter = trim($_GET['phone'] ?? '');
$eventFilter = $_GET['event'] ?? '';
$dateFrom    = $_GET['date_from'] ?? date('Y-m-d', strtotime('-7 days'));
$dateTo      = $_GET['date_to']   ?? date('Y-m-d');

if ($tab === 'brevo') {
    $params = ['limit' => $brevoLimit, 'offset' => $brevoPage * $brevoLimit, 'sort' => 'desc'];
    if ($dateFrom)    $params['startDate']   = $dateFrom;
    if ($dateTo)      $params['endDate']     = $dateTo;
    if ($phoneFilter) $params['phoneNumber'] = $phoneFilter;
    if ($eventFilter) $params['event']       = $eventFilter;

    $result = brevo_api_get('transactionalSMS/statistics/events', $params);
    if (isset($result['_error'])) {
        $brevoError = $result['_error'];
    } else {
        $brevoRows = $result['events'] ?? [];
    }
}

// ── Pending tab: query CRM queue ──────────────────────────────────────────────
$pendingRows  = [];
$pendingTotal = 0;
$pendingPages = 1;
$pPage        = max(1, (int)($_GET['ppage'] ?? 1));
$perPage      = 50;

if ($tab === 'pending') {
    $pPhoneFilter = trim($_GET['pphone'] ?? '');
    $offset       = ($pPage - 1) * $perPage;
    $where        = ["q.status = 'pending'"];
    $pParams      = [];
    if ($pPhoneFilter) { $where[] = 'q.phone_number LIKE ?'; $pParams[] = '%' . $pPhoneFilter . '%'; }
    $whereClause = 'WHERE ' . implode(' AND ', $where);

    try {
        $cs = $db->prepare("SELECT COUNT(*) FROM sms_queue q {$whereClause}");
        $cs->execute($pParams);
        $pendingTotal = (int)$cs->fetchColumn();
        $pendingPages = max(1, (int)ceil($pendingTotal / $perPage));
    } catch (Throwable $e) {}

    try {
        $stmt = $db->prepare("
            SELECT q.id, q.phone_number, q.recipient_name, q.rendered_message, q.status,
                   COALESCE(q.attempts, 0)  AS attempts,
                   q.error_message          AS last_error,
                   q.next_attempt_at, q.scheduled_at, q.lead_id, q.created_at,
                   t.name AS template_name,
                   a.appointment_date
            FROM   sms_queue q
            LEFT   JOIN sms_templates t  ON t.id = q.template_id
            LEFT   JOIN appointments  a  ON a.id = q.entity_id AND q.entity_type = 'appointment'
            {$whereClause}
            ORDER  BY q.scheduled_at ASC
            LIMIT  {$perPage} OFFSET {$offset}
        ");
        $stmt->execute($pParams);
        $pendingRows = $stmt->fetchAll();
    } catch (Throwable $e) {
        try {
            $stmt = $db->prepare("
                SELECT q.id, q.phone_number, q.recipient_name, q.rendered_message, q.status,
                       0 AS attempts, '' AS last_error, NULL AS next_attempt_at,
                       q.scheduled_at, q.lead_id, q.created_at,
                       COALESCE(t.name, '') AS template_name, NULL AS appointment_date
                FROM   sms_queue q
                LEFT   JOIN sms_templates t ON t.id = q.template_id
                {$whereClause}
                ORDER  BY q.scheduled_at ASC
                LIMIT  {$perPage} OFFSET {$offset}
            ");
            $stmt->execute($pParams);
            $pendingRows = $stmt->fetchAll();
        } catch (Throwable $e2) {}
    }
}

// Badge count for pending tab
$pendingCount = 0;
try {
    $pendingCount = (int)$db->query("SELECT COUNT(*) FROM sms_queue WHERE status = 'pending'")->fetchColumn();
} catch (Throwable $e) {}

renderHeader('SMS Logs', 'sms-logs');
?>

<style>
  .log-tabs{display:flex;gap:0;border-bottom:2px solid var(--border);margin-bottom:20px}
  .log-tab{padding:9px 20px;font-size:13px;font-weight:600;cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-2px;color:var(--muted);text-decoration:none;display:flex;align-items:center;gap:6px}
  .log-tab.active{color:var(--teal,#0d9488);border-bottom-color:var(--teal,#0d9488)}
  .log-tab:hover:not(.active){color:var(--navy)}
  .tab-badge{background:#ef4444;color:white;font-size:10px;font-weight:700;padding:1px 6px;border-radius:10px;line-height:1.5}
  .filter-bar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px}
  .filter-bar input,.filter-bar select{padding:7px 12px;border:1px solid var(--border);border-radius:6px;font-size:13px}
  .status-pill{display:inline-block;padding:2px 9px;border-radius:12px;font-size:11px;font-weight:700;white-space:nowrap}
  .pill-pending   {background:#fef3c720;color:#d97706;border:1px solid #fde68a}
  .pill-processing{background:#eff6ff;color:#2563eb;border:1px solid #bfdbfe}
  .pill-sent      {background:#f0fdf4;color:#16a34a;border:1px solid #bbf7d0}
  .pill-failed    {background:#fef2f2;color:#dc2626;border:1px solid #fecaca}
  .pill-bounce    {background:#fff7ed;color:#d97706;border:1px solid #fed7aa}
  .pill-muted     {background:#f8fafc;color:#94a3b8;border:1px solid #e2e8f0}
  .err-text  {font-size:11px;color:#dc2626;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;margin-top:2px}
  .retry-note{font-size:11px;color:#d97706;margin-top:2px}
  .pager{display:flex;gap:6px;align-items:center;margin-top:16px;flex-wrap:wrap}
  .pager a,.pager span{padding:5px 12px;border-radius:6px;font-size:13px;border:1px solid var(--border);text-decoration:none;color:var(--slate)}
  .pager a:hover{background:var(--bg)}
  .pager .current{background:var(--teal,#0d9488);color:white;border-color:var(--teal,#0d9488)}
  .brevo-badge{display:inline-flex;align-items:center;gap:5px;font-size:11px;background:#f0fdf4;color:#16a34a;border:1px solid #bbf7d0;border-radius:6px;padding:2px 8px;font-weight:600}
</style>

<div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;flex-wrap:wrap">
  <h2 style="margin:0;font-size:18px;font-weight:700;color:var(--navy)">SMS Logs</h2>
  <span class="brevo-badge">&#9679; Live from Brevo</span>
  <a href="sms_templates.php" style="margin-left:auto" class="btn btn-secondary btn-sm">← Templates</a>
</div>

<!-- Tabs -->
<div class="log-tabs">
  <a href="?tab=brevo&date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>&phone=<?= urlencode($phoneFilter) ?>&event=<?= urlencode($eventFilter) ?>"
     class="log-tab <?= $tab === 'brevo' ? 'active' : '' ?>">
    Brevo History
  </a>
  <a href="?tab=pending" class="log-tab <?= $tab === 'pending' ? 'active' : '' ?>">
    Pending Queue
    <?php if ($pendingCount > 0): ?>
    <span class="tab-badge"><?= $pendingCount ?></span>
    <?php endif; ?>
  </a>
</div>

<?php if ($tab === 'brevo'): ?>

<!-- ── BREVO HISTORY TAB ─────────────────────────────────────────────────── -->
<form method="GET" class="filter-bar">
  <input type="hidden" name="tab" value="brevo">
  <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>" style="width:145px">
  <span style="font-size:13px;color:var(--muted)">to</span>
  <input type="date" name="date_to"   value="<?= htmlspecialchars($dateTo) ?>" style="width:145px">
  <input type="text" name="phone"     value="<?= clean($phoneFilter) ?>" placeholder="Filter by phone…" style="min-width:170px">
  <select name="event">
    <option value="">All events</option>
    <?php
    $eventOptions = ['requests' => 'Sent', 'delivered' => 'Delivered', 'soft_bounces' => 'Soft Bounce', 'hard_bounces' => 'Hard Bounce', 'rejected' => 'Rejected'];
    foreach ($eventOptions as $val => $lbl):
    ?>
    <option value="<?= $val ?>" <?= $eventFilter === $val ? 'selected' : '' ?>><?= $lbl ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn btn-primary btn-sm">Filter</button>
  <?php if ($phoneFilter || $eventFilter): ?>
  <a href="?tab=brevo&date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>" class="btn btn-secondary btn-sm">Clear</a>
  <?php endif; ?>
  <span style="font-size:12px;color:var(--muted);margin-left:4px"><?= number_format(count($brevoRows)) ?> record(s)</span>
</form>

<?php if ($brevoError): ?>
<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;color:#dc2626;font-size:13px;margin-bottom:16px">
  <strong>Brevo API error:</strong> <?= clean($brevoError) ?>
</div>

<?php elseif (empty($brevoRows)): ?>
<div class="card" style="padding:48px;text-align:center;color:var(--muted);font-size:13px">
  No SMS events found in Brevo for the selected date range.
</div>

<?php else: ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Phone</th>
          <th>Sender</th>
          <th>Date</th>
          <th>Status</th>
          <th>Reason</th>
          <th>Message ID</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($brevoRows as $r):
          $status  = brevo_sms_status($r['event'] ?? '');
          $sentAt  = !empty($r['date']) ? strtotime($r['date']) : 0;
          $reason  = trim($r['reason'] ?? '');
          $msgId   = $r['messageId'] ?? '—';
        ?>
        <tr>
          <td>
            <div style="font-family:monospace;font-size:13px;font-weight:600"><?= clean($r['phoneNumber'] ?? '—') ?></div>
          </td>

          <td style="font-size:12px;color:var(--muted)"><?= clean($r['sender'] ?? '—') ?></td>

          <td style="white-space:nowrap">
            <?php if ($sentAt): ?>
            <div style="font-size:12px;color:var(--navy)"><?= date('d M Y', $sentAt) ?></div>
            <div style="font-size:12px;color:var(--muted)"><?= date('g:i A', $sentAt) ?></div>
            <?php else: ?>
            <span style="color:var(--muted);font-size:12px">—</span>
            <?php endif; ?>
          </td>

          <td>
            <span class="status-pill <?= $status['class'] ?>"><?= $status['label'] ?></span>
          </td>

          <td style="font-size:12px;color:#dc2626;max-width:200px;word-break:break-word">
            <?= $reason ? clean($reason) : '<span style="color:var(--muted)">—</span>' ?>
          </td>

          <td style="font-family:monospace;font-size:11px;color:var(--muted);max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= clean($msgId) ?>">
            <?= clean($msgId) ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Prev/Next navigation (Brevo SMS has no total count) -->
  <div class="pager" style="padding:12px 16px">
    <?php
    $qs = http_build_query(array_filter(['tab' => 'brevo', 'phone' => $phoneFilter, 'event' => $eventFilter, 'date_from' => $dateFrom, 'date_to' => $dateTo]));
    if ($brevoPage > 0): ?>
    <a href="?bpage=<?= $brevoPage - 1 ?>&<?= $qs ?>">← Previous</a>
    <?php endif; ?>
    <span style="font-size:12px;color:var(--muted)">Page <?= $brevoPage + 1 ?></span>
    <?php if (count($brevoRows) === $brevoLimit): ?>
    <a href="?bpage=<?= $brevoPage + 1 ?>&<?= $qs ?>">Next →</a>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php else: ?>

<!-- ── PENDING QUEUE TAB ──────────────────────────────────────────────────── -->
<?php
$pPhoneFilter = trim($_GET['pphone'] ?? '');
?>

<!-- Preview modal -->
<div id="preview-modal" style="display:none;position:fixed;inset:0;z-index:1000;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(520px,95vw);display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="display:flex;align-items:center;gap:12px;padding:14px 20px;border-bottom:1px solid var(--border);flex-shrink:0">
      <div style="flex:1;min-width:0">
        <div id="pm-name" style="font-weight:700;font-size:14px;color:var(--navy)"></div>
        <div id="pm-to"   style="font-size:12px;color:var(--muted);margin-top:2px"></div>
      </div>
      <button onclick="closePreview()" style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px;border-radius:4px">✕</button>
    </div>
    <div style="padding:20px">
      <div id="pm-body" style="background:#f1f5f9;border-radius:8px;padding:16px;font-size:13px;line-height:1.7;white-space:pre-wrap;max-height:300px;overflow-y:auto;color:var(--navy)"></div>
    </div>
  </div>
</div>

<form method="GET" class="filter-bar">
  <input type="hidden" name="tab" value="pending">
  <input type="text" name="pphone" value="<?= clean($pPhoneFilter) ?>" placeholder="Search phone number…" style="min-width:200px">
  <button type="submit" class="btn btn-primary btn-sm">Filter</button>
  <?php if ($pPhoneFilter): ?>
  <a href="?tab=pending" class="btn btn-secondary btn-sm">Clear</a>
  <?php endif; ?>
  <span style="font-size:12px;color:var(--muted);margin-left:4px"><?= number_format($pendingTotal) ?> pending</span>
</form>

<div class="card" style="padding:0">
  <?php if ($pendingRows): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th style="width:50px">#</th>
          <th>Recipient</th>
          <th>Message / Template</th>
          <th>Course Date</th>
          <th>Scheduled</th>
          <th>Lead</th>
          <?php if ($isAdmin): ?><th style="width:130px">Actions</th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pendingRows as $r):
          $preview = htmlspecialchars(json_encode(clean($r['recipient_name'] ?? '')));
          $toLabel = htmlspecialchars(json_encode(clean(($r['recipient_name'] ? $r['recipient_name'] . ' ' : '') . '<' . $r['phone_number'] . '>')));
        ?>
        <tr>
          <td style="font-family:monospace;font-size:12px;color:var(--muted)"><?= (int)$r['id'] ?></td>

          <td>
            <div style="font-weight:600;font-size:13px"><?= clean($r['recipient_name'] ?? '') ?></div>
            <div style="font-size:12px;color:var(--muted);font-family:monospace"><?= clean($r['phone_number']) ?></div>
          </td>

          <td style="max-width:240px">
            <div style="font-size:13px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= clean($r['rendered_message']) ?>">
              <?= clean(mb_strimwidth($r['rendered_message'], 0, 60, '…', 'UTF-8')) ?>
            </div>
            <?php if (!empty($r['template_name'])): ?>
            <div style="font-size:11px;color:var(--muted);margin-top:2px">&#128172; <?= clean($r['template_name']) ?></div>
            <?php endif; ?>
            <?php if (!empty($r['last_error'])): ?>
            <div class="err-text" title="<?= clean($r['last_error']) ?>">&#9888; <?= clean(mb_strimwidth($r['last_error'], 0, 80, '…')) ?></div>
            <?php endif; ?>
          </td>

          <td style="white-space:nowrap">
            <?php if (!empty($r['appointment_date']) && $r['appointment_date'] !== '0000-00-00'): ?>
            <span style="font-size:12px;font-weight:600;color:var(--navy)"><?= date('d F, Y', strtotime($r['appointment_date'])) ?></span>
            <?php else: ?>
            <span style="color:var(--muted);font-size:12px">—</span>
            <?php endif; ?>
          </td>

          <td style="white-space:nowrap">
            <?php if (!empty($r['scheduled_at'])): ?>
            <div style="font-size:12px;font-weight:700;color:#0d9488">&#8987; <?= date('d F, Y', strtotime($r['scheduled_at'])) ?></div>
            <div style="font-size:12px;font-weight:600;color:#0d9488"><?= date('g:i A', strtotime($r['scheduled_at'])) ?></div>
            <?php if (!empty($r['next_attempt_at'])): ?>
            <div class="retry-note">&#8635; retry <?= date('d F g:i A', strtotime($r['next_attempt_at'])) ?></div>
            <?php endif; ?>
            <?php else: ?>
            <span style="color:var(--muted);font-size:12px">—</span>
            <?php endif; ?>
          </td>

          <td>
            <?php if ($r['lead_id']): ?>
            <a href="lead_view.php?id=<?= (int)$r['lead_id'] ?>" class="btn btn-secondary btn-sm" style="font-size:11px">#<?= (int)$r['lead_id'] ?></a>
            <?php else: ?>
            <span style="color:var(--muted);font-size:12px">—</span>
            <?php endif; ?>
          </td>

          <?php if ($isAdmin): ?>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <button type="button" class="btn btn-secondary btn-sm" style="font-size:10px;padding:2px 8px"
                onclick="showPreview(<?= (int)$r['id'] ?>, <?= $preview ?>, <?= $toLabel ?>)">&#128065; Preview</button>
              <button type="button" class="btn btn-danger btn-sm" style="font-size:10px;padding:2px 8px"
                onclick="cancelLogItem(this, <?= (int)$r['id'] ?>)">Cancel</button>
            </div>
          </td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($pendingPages > 1): ?>
  <div class="pager" style="padding:12px 16px">
    <?php
    $qs = http_build_query(array_filter(['tab' => 'pending', 'pphone' => $pPhoneFilter]));
    for ($p = 1; $p <= $pendingPages; $p++):
    ?>
    <?php if ($p === $pPage): ?>
      <span class="current"><?= $p ?></span>
    <?php elseif ($p === 1 || $p === $pendingPages || abs($p - $pPage) <= 2): ?>
      <a href="?ppage=<?= $p ?>&<?= $qs ?>"><?= $p ?></a>
    <?php elseif (abs($p - $pPage) === 3): ?>
      <span style="color:var(--muted)">…</span>
    <?php endif; ?>
    <?php endfor; ?>
    <span style="font-size:12px;color:var(--muted);margin-left:6px">Page <?= $pPage ?> of <?= $pendingPages ?></span>
  </div>
  <?php endif; ?>

  <?php else: ?>
  <div style="padding:48px;text-align:center;color:var(--muted);font-size:13px">
    <?= $pPhoneFilter ? 'No pending SMS messages match the filter.' : 'No pending SMS messages in the queue.' ?>
  </div>
  <?php endif; ?>
</div>

<script>
function cancelLogItem(btn, queueId) {
  if (!confirm('Cancel this scheduled SMS?')) return;
  btn.disabled = true;
  btn.textContent = '...';
  fetch('sms_logs.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: 'cancel_queue_item=1&ajax=1&queue_id=' + queueId
  })
  .then(function(r) { return r.json(); })
  .then(function(d) {
    if (d.success && d.cancelled > 0) {
      var row = btn.closest('tr');
      if (row) row.style.opacity = '0.4';
      setTimeout(function() { if (row) row.style.display = 'none'; }, 400);
    } else {
      btn.textContent = 'Cancel';
      btn.disabled = false;
      alert('Could not cancel — SMS may have already been sent.');
    }
  })
  .catch(function() { btn.textContent = 'Cancel'; btn.disabled = false; });
}

function showPreview(queueId, recipientName, toLabel) {
  var modal = document.getElementById('preview-modal');
  document.getElementById('pm-name').textContent = recipientName || 'SMS Preview';
  document.getElementById('pm-to').textContent   = 'To: ' + toLabel;
  document.getElementById('pm-body').textContent  = 'Loading…';
  modal.style.display = 'flex';
  fetch('sms_logs.php?preview=' + queueId)
    .then(function(r) { return r.json(); })
    .then(function(d) {
      document.getElementById('pm-body').textContent = d.rendered_message || '(no message content)';
    })
    .catch(function() {
      document.getElementById('pm-body').textContent = 'Failed to load preview.';
    });
}

function closePreview() {
  document.getElementById('preview-modal').style.display = 'none';
  document.getElementById('pm-body').textContent = '';
}

document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closePreview(); });
var pm = document.getElementById('preview-modal');
if (pm) pm.addEventListener('click', function(e) { if (e.target === this) closePreview(); });
</script>

<?php endif; ?>

<?php renderFooter(); ?>

<?php
require_once 'config.php';
require_once 'includes/layout.php';
require_once 'includes/brevo_api.php';
requireLogin();

$db          = getDB();
$currentUser = currentUser();
$isAdmin     = ($currentUser['role'] ?? '') === 'admin';

// ── AJAX: preview pending email ───────────────────────────────────────────────
if (isset($_GET['preview'])) {
    $qId = (int)($_GET['preview'] ?? 0);
    header('Content-Type: application/json');
    if ($qId > 0) {
        try {
            $ps = $db->prepare("SELECT body_html, subject, recipient_name, recipient_email FROM email_queue WHERE id=?");
            $ps->execute([$qId]);
            $pr = $ps->fetch();
            echo json_encode($pr ?: ['body_html' => '', 'subject' => 'Not found', 'recipient_name' => '', 'recipient_email' => '']);
        } catch (Throwable $e) {
            echo json_encode(['body_html' => '', 'subject' => 'Error', 'recipient_name' => '', 'recipient_email' => '']);
        }
    } else {
        echo json_encode(['body_html' => '', 'subject' => 'Invalid ID', 'recipient_name' => '', 'recipient_email' => '']);
    }
    exit;
}

// ── AJAX: cancel pending email ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_queue_item']) && $isAdmin) {
    $queueId   = (int)($_POST['queue_id'] ?? 0);
    $cancelled = 0;
    if ($queueId > 0) {
        $stmt = $db->prepare("DELETE FROM email_queue WHERE id = ? AND status = 'pending'");
        $stmt->execute([$queueId]);
        $cancelled = $stmt->rowCount();
    }
    if (!empty($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'cancelled' => $cancelled]);
        exit;
    }
    header('Location: email_logs.php?tab=pending');
    exit;
}

$tab = $_GET['tab'] ?? 'brevo';

// ── Brevo tab: fetch from Brevo API ──────────────────────────────────────────
$brevoRows  = [];
$brevoError = '';
$brevoLimit = 100;
$brevoPage  = max(0, (int)($_GET['bpage'] ?? 0));

$emailFilter = trim($_GET['email'] ?? '');
$eventFilter = $_GET['event'] ?? '';
$dateFrom    = $_GET['date_from'] ?? date('Y-m-d', strtotime('-7 days'));
$dateTo      = $_GET['date_to']   ?? date('Y-m-d');

if ($tab === 'brevo') {
    // /v3/smtp/statistics/events only needs a date range — no email/templateId required
    $params = ['limit' => $brevoLimit, 'offset' => $brevoPage * $brevoLimit, 'sort' => 'desc'];
    if ($dateFrom)    $params['startDate'] = $dateFrom;
    if ($dateTo)      $params['endDate']   = $dateTo;
    if ($emailFilter) $params['email']     = $emailFilter;
    if ($eventFilter) $params['event']     = $eventFilter;

    $result = brevo_api_get('smtp/statistics/events', $params);
    if (isset($result['_error'])) {
        $brevoError = $result['_error'];
    } else {
        $brevoRows = $result['events'] ?? [];
    }
}

// ── Pending tab: query CRM queue ──────────────────────────────────────────────
$pendingRows   = [];
$pendingTotal  = 0;
$pendingPages  = 1;
$pPage         = max(1, (int)($_GET['ppage'] ?? 1));
$perPage       = 50;

if ($tab === 'pending') {
    $pEmailFilter = trim($_GET['pemail'] ?? '');
    $offset       = ($pPage - 1) * $perPage;
    $where        = ["q.status = 'pending'"];
    $pParams      = [];
    if ($pEmailFilter) { $where[] = 'q.recipient_email LIKE ?'; $pParams[] = '%' . $pEmailFilter . '%'; }
    $whereClause = 'WHERE ' . implode(' AND ', $where);

    try {
        $cs = $db->prepare("SELECT COUNT(*) FROM email_queue q {$whereClause}");
        $cs->execute($pParams);
        $pendingTotal = (int)$cs->fetchColumn();
        $pendingPages = max(1, (int)ceil($pendingTotal / $perPage));
    } catch (Throwable $e) {}

    try {
        $stmt = $db->prepare("
            SELECT q.id, q.recipient_email, q.recipient_name, q.subject, q.status,
                   COALESCE(q.attempts, 0)                             AS attempts,
                   COALESCE(q.last_error, q.error_message)             AS last_error,
                   q.next_attempt_at, q.scheduled_at, q.lead_id,
                   t.title AS template_title,
                   COALESCE(q.course_date, a.appointment_date)         AS appointment_date,
                   t.cc_emails, t.bcc_emails
            FROM   email_queue q
            LEFT   JOIN email_templates t ON t.id = q.template_id
            LEFT   JOIN appointments a    ON a.id = q.appointment_id
            {$whereClause}
            ORDER  BY q.scheduled_at ASC
            LIMIT  {$perPage} OFFSET {$offset}
        ");
        $stmt->execute($pParams);
        $pendingRows = $stmt->fetchAll();
    } catch (Throwable $e) {
        try {
            $stmt = $db->prepare("
                SELECT q.id, q.recipient_email, q.recipient_name, q.subject, q.status,
                       0 AS attempts, '' AS last_error, NULL AS next_attempt_at,
                       q.scheduled_at, q.lead_id, '' AS template_title, NULL AS appointment_date,
                       NULL AS cc_emails, NULL AS bcc_emails
                FROM   email_queue q {$whereClause}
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
    $pendingCount = (int)$db->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn();
} catch (Throwable $e) {}

renderHeader('Email Logs', 'email-logs');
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
  .pill-opened    {background:#eff6ff;color:#2563eb;border:1px solid #bfdbfe}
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
  <h2 style="margin:0;font-size:18px;font-weight:700;color:var(--navy)">Email Logs</h2>
  <span class="brevo-badge">&#9679; Live from Brevo</span>
  <a href="email_templates.php" style="margin-left:auto" class="btn btn-secondary btn-sm">← Templates</a>
</div>

<!-- Tabs -->
<div class="log-tabs">
  <a href="?tab=brevo&date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>&email=<?= urlencode($emailFilter) ?>"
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
  <input type="text" name="email"     value="<?= clean($emailFilter) ?>" placeholder="Filter by email…" style="min-width:210px">
  <select name="event">
    <option value="">All events</option>
    <?php
    $eventOptions = [
        'requests'      => 'Sent',
        'delivered'     => 'Delivered',
        'opened'        => 'Opened',
        'clicks'        => 'Clicked',
        'soft_bounces'  => 'Soft Bounce',
        'hard_bounces'  => 'Hard Bounce',
        'spam'          => 'Spam',
        'unsubscribes'  => 'Unsubscribed',
        'blocked'       => 'Blocked',
        'invalid_email' => 'Invalid Email',
    ];
    foreach ($eventOptions as $val => $lbl):
    ?>
    <option value="<?= $val ?>" <?= $eventFilter === $val ? 'selected' : '' ?>><?= $lbl ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn btn-primary btn-sm">Filter</button>
  <?php if ($emailFilter || $eventFilter): ?>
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
  No email events found in Brevo for the selected date range.
</div>

<?php else: ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>To</th>
          <th>Subject</th>
          <th>Date</th>
          <th>Event</th>
          <th>Reason</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($brevoRows as $r):
          // /v3/smtp/statistics/events returns one row per event
          $toEmail = $r['email']   ?? '—';
          $subject = $r['subject'] ?? '—';
          $event   = $r['event']   ?? '';
          $reason  = trim($r['reason'] ?? '');
          $sentAt  = !empty($r['date']) ? strtotime($r['date']) : 0;
          $status  = brevo_email_status([['name' => $event]]);
        ?>
        <tr>
          <td style="font-size:13px"><?= clean($toEmail) ?></td>

          <td style="max-width:260px">
            <div style="font-size:13px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= clean($subject) ?>">
              <?= clean($subject) ?>
            </div>
          </td>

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
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Prev/Next navigation (events API has no total count) -->
  <div class="pager" style="padding:12px 16px">
    <?php
    $qs = http_build_query(array_filter(['tab' => 'brevo', 'email' => $emailFilter, 'event' => $eventFilter, 'date_from' => $dateFrom, 'date_to' => $dateTo]));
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
$pEmailFilter = trim($_GET['pemail'] ?? '');
?>

<!-- Preview modal (pending only — body_html stored in CRM) -->
<div id="preview-modal" style="display:none;position:fixed;inset:0;z-index:1000;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(860px,95vw);height:85vh;display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="display:flex;align-items:center;gap:12px;padding:14px 20px;border-bottom:1px solid var(--border);flex-shrink:0">
      <div style="flex:1;min-width:0">
        <div id="pm-subject" style="font-weight:700;font-size:14px;color:var(--navy);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"></div>
        <div id="pm-to" style="font-size:12px;color:var(--muted);margin-top:2px"></div>
      </div>
      <button onclick="closePreview()" style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px;border-radius:4px">✕</button>
    </div>
    <div style="flex:1;overflow:hidden;background:#f1f5f9;padding:16px">
      <iframe id="pm-frame" style="width:100%;height:100%;border:none;background:white;border-radius:8px" sandbox="allow-same-origin"></iframe>
    </div>
  </div>
</div>

<form method="GET" class="filter-bar">
  <input type="hidden" name="tab" value="pending">
  <input type="text" name="pemail" value="<?= clean($pEmailFilter) ?>" placeholder="Search recipient email…" style="min-width:220px">
  <button type="submit" class="btn btn-primary btn-sm">Filter</button>
  <?php if ($pEmailFilter): ?>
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
          <th>Subject / Template</th>
          <th>Course Date</th>
          <th>Scheduled</th>
          <th>Lead</th>
          <?php if ($isAdmin): ?><th style="width:130px">Actions</th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pendingRows as $r):
          $hasError = !empty($r['last_error']);
        ?>
        <tr>
          <td style="font-family:monospace;font-size:12px;color:var(--muted)"><?= (int)$r['id'] ?></td>

          <td>
            <div style="font-weight:600;font-size:13px"><?= clean($r['recipient_name'] ?? '') ?></div>
            <div style="font-size:12px;color:var(--muted)"><?= clean($r['recipient_email']) ?></div>
          </td>

          <td style="max-width:240px">
            <div style="font-size:13px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= clean($r['subject']) ?>"><?= clean($r['subject']) ?></div>
            <?php if (!empty($r['template_title'])): ?>
            <div style="font-size:11px;color:var(--muted);margin-top:2px">&#128231; <?= clean($r['template_title']) ?></div>
            <?php endif; ?>
            <?php if ($hasError): ?>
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
            <div style="font-size:12px;font-weight:700;color:#0d9488">&#8987; <?= date('d M Y', strtotime($r['scheduled_at'])) ?></div>
            <div style="font-size:12px;font-weight:600;color:#0d9488"><?= date('H:i', strtotime($r['scheduled_at'])) ?></div>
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
                onclick="showPreview(<?= (int)$r['id'] ?>, <?= htmlspecialchars(json_encode(clean($r['subject']))) ?>, <?= htmlspecialchars(json_encode(clean(($r['recipient_name'] ? $r['recipient_name'] . ' ' : '') . '<' . $r['recipient_email'] . '>'))) ?>)">&#128065; Preview</button>
              <?php
                $lgCcList  = array_values(array_filter(array_map('trim', explode(',', $r['cc_emails'] ?? ''))));
                $lgBccList = array_values(array_filter(array_map('trim', explode(',', $r['bcc_emails'] ?? ''))));
                if ($lgCcList || $lgBccList):
                  $lgRecipJson = htmlspecialchars(json_encode(['cc' => $lgCcList, 'bcc' => $lgBccList]), ENT_QUOTES, 'UTF-8');
              ?>
              <button type="button" class="btn-view-recipients" data-recipients="<?= $lgRecipJson ?>"
                style="font-size:10px;padding:2px 8px;border:1px solid #bfdbfe;border-radius:4px;background:#eff6ff;color:#1d4ed8;cursor:pointer;font-weight:600">CC/BCC</button>
              <?php endif; ?>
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
    $qs = http_build_query(array_filter(['tab' => 'pending', 'pemail' => $pEmailFilter]));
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
    <?= $pEmailFilter ? 'No pending emails match the filter.' : 'No pending emails in the queue.' ?>
  </div>
  <?php endif; ?>
</div>

<script>
function cancelLogItem(btn, queueId) {
  if (!confirm('Cancel this scheduled email?')) return;
  btn.disabled = true;
  btn.textContent = '...';
  fetch('email_logs.php', {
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
      alert('Could not cancel — email may have already been sent.');
    }
  })
  .catch(function() { btn.textContent = 'Cancel'; btn.disabled = false; });
}

function showPreview(queueId, subject, toLabel) {
  var modal = document.getElementById('preview-modal');
  var frame = document.getElementById('pm-frame');
  document.getElementById('pm-subject').textContent = subject;
  document.getElementById('pm-to').textContent = 'To: ' + toLabel;
  frame.srcdoc = '<div style="font-family:sans-serif;padding:40px;color:#64748b;text-align:center">Loading preview…</div>';
  modal.style.display = 'flex';
  fetch('email_logs.php?preview=' + queueId)
    .then(function(r) { return r.json(); })
    .then(function(d) {
      frame.srcdoc = d.body_html ||
        '<div style="font-family:sans-serif;padding:40px;color:#94a3b8;text-align:center">No HTML content stored.</div>';
    })
    .catch(function() {
      frame.srcdoc = '<div style="font-family:sans-serif;padding:40px;color:#dc2626;text-align:center">Failed to load preview.</div>';
    });
}

function closePreview() {
  document.getElementById('preview-modal').style.display = 'none';
  document.getElementById('pm-frame').srcdoc = '';
}

document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closePreview(); });
var pm = document.getElementById('preview-modal');
if (pm) pm.addEventListener('click', function(e) { if (e.target === this) closePreview(); });
</script>

<?php endif; ?>

<!-- CC/BCC Recipients Popup ─────────────────────────────────────────────────
     Shared across tabs. Each "CC/BCC" button carries recipient JSON in
     data-recipients; clicking it populates and opens this dialog. -->
<div id="recipients-popup-backdrop" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:1050;align-items:flex-start;justify-content:center;padding:60px 20px;overflow-y:auto">
  <div style="background:white;border-radius:12px;width:480px;max-width:100%;box-shadow:0 20px 50px rgba(0,0,0,0.2);overflow:hidden">
    <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--border)">
      <div style="font-weight:600;font-size:15px;color:var(--navy)">CC / BCC Recipients</div>
      <button type="button" onclick="closeRecipientsPopup()" aria-label="Close"
        style="background:transparent;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 6px;line-height:1">×</button>
    </div>
    <div id="recipients-popup-body" style="padding:20px;display:flex;flex-direction:column;gap:16px;max-height:60vh;overflow-y:auto"></div>
    <div style="padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end">
      <button type="button" onclick="closeRecipientsPopup()"
        style="background:transparent;border:1px solid var(--border);border-radius:6px;padding:6px 14px;font-size:12px;cursor:pointer;color:var(--slate)">Close</button>
    </div>
  </div>
</div>
<script>
(function () {
  var rpBackdrop = document.getElementById('recipients-popup-backdrop');
  var rpBody     = document.getElementById('recipients-popup-body');

  function rpEsc(s) {
    if (s == null) return '';
    return String(s).replace(/[&<>"']/g, function(m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  function rpPill(email, bg, fg, border) {
    return '<span style="display:inline-flex;align-items:center;background:' + bg + ';color:' + fg +
           ';border:1px solid ' + border + ';font-size:12px;padding:4px 10px;border-radius:20px;font-weight:500">' +
           rpEsc(email) + '</span>';
  }

  function openRecipientsPopup(data) {
    var cc  = Array.isArray(data.cc)  ? data.cc.filter(Boolean)  : [];
    var bcc = Array.isArray(data.bcc) ? data.bcc.filter(Boolean) : [];
    var html = '';
    if (cc.length) {
      html += '<div><div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:8px">CC (' + cc.length + ')</div>' +
              '<div style="display:flex;flex-wrap:wrap;gap:6px">' + cc.map(function(e) { return rpPill(e,'#eff6ff','#1d4ed8','#bfdbfe'); }).join('') + '</div></div>';
    }
    if (bcc.length) {
      html += '<div><div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:8px">BCC (' + bcc.length + ')</div>' +
              '<div style="display:flex;flex-wrap:wrap;gap:6px">' + bcc.map(function(e) { return rpPill(e,'#fdf4ff','#7c3aed','#e9d5ff'); }).join('') + '</div></div>';
    }
    if (!html) {
      html = '<div style="text-align:center;padding:24px;color:var(--muted);font-size:13px">No CC or BCC recipients.</div>';
    }
    rpBody.innerHTML = html;
    rpBackdrop.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }

  window.closeRecipientsPopup = function () {
    rpBackdrop.style.display = 'none';
    document.body.style.overflow = '';
  };

  document.querySelectorAll('.btn-view-recipients').forEach(function (btn) {
    btn.addEventListener('click', function () {
      try { openRecipientsPopup(JSON.parse(btn.getAttribute('data-recipients'))); }
      catch(e) { console.error('Bad recipients data', e); }
    });
  });

  rpBackdrop.addEventListener('click', function(e) {
    if (e.target === rpBackdrop) closeRecipientsPopup();
  });

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && rpBackdrop.style.display === 'flex') closeRecipientsPopup();
  });
})();
</script>

<?php renderFooter(); ?>

<?php
require_once 'config.php';
require_once 'includes/layout.php';
require_once 'modules/sms/helpers.php';
require_once 'modules/sms/SmsTemplateService.php';
require_once 'modules/sms/SmsQueueService.php';
require_once 'modules/sms/SmsConditionService.php';
requireLogin();

$db          = getDB();
$currentUser = currentUser();
$isAdmin     = ($currentUser['role'] ?? '') === 'admin';

$templateSvc  = new SmsTemplateService($db);
$queueSvc     = new SmsQueueService($db);
$conditionSvc = new SmsConditionService($db);

// ── SMS Preview AJAX endpoint ────────────────────────────────────────────────
if (isset($_GET['sms_preview'])) {
    $qId = (int)($_GET['sms_preview'] ?? 0);
    header('Content-Type: application/json');
    if ($qId > 0) {
        try {
            $ps = $db->prepare("
                SELECT q.rendered_message, q.recipient_name, q.phone_number,
                       COALESCE(q.template_name_snapshot, t.name, '') AS template_name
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

// ── Actions ────────────────────────────────────────────────────────────────────

if ($isAdmin) {
    if (isset($_GET['delete'])) {
        $templateSvc->delete((int)$_GET['delete']);
        setFlash('success', 'SMS template deleted.');
        header('Location: sms_templates.php'); exit;
    }

    if (isset($_GET['toggle'])) {
        $templateSvc->toggle((int)$_GET['toggle']);
        header('Location: sms_templates.php'); exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_queue_item'])) {
        $queueId   = (int)($_POST['queue_id'] ?? 0);
        $cancelled = $queueId > 0 ? $conditionSvc->cancelPending([$queueId]) : 0;
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'cancelled' => $cancelled]); exit;
        }
        setFlash($cancelled ? 'success' : 'error', $cancelled ? 'SMS cancelled.' : 'SMS not found or already sent.');
        header('Location: sms_templates.php#pending'); exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_failed'])) {
        $queueSvc->clearFailed();
        setFlash('success', 'Failed SMS cleared.');
        header('Location: sms_templates.php#failed'); exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_sent'])) {
        $queueSvc->clearSent();
        setFlash('success', 'Sent history cleared.');
        header('Location: sms_templates.php#sent'); exit;
    }

    // Handle export
    if (isset($_GET['export'])) {
        $tId  = (int)$_GET['export'];
        $tmpl = $db->prepare("SELECT * FROM sms_templates WHERE id=?");
        $tmpl->execute([$tId]);
        $tmpl = $tmpl->fetch();
        if ($tmpl) {
            $cStmt = $db->prepare("SELECT * FROM sms_conditions WHERE template_id=? ORDER BY id");
            $cStmt->execute([$tId]);
            $exportData = [
                'type'        => 'sms_template',
                'version'     => '1.0',
                'exported_at' => date('c'),
                'template'    => [
                    'category'    => $tmpl['category'] ?? 'orders',
                    'name'        => $tmpl['name'],
                    'slug'        => $tmpl['slug'],
                    'body_text'   => $tmpl['body_text'],
                    'sender_name' => $tmpl['sender_name'],
                    'is_active'   => (int)$tmpl['is_active'],
                ],
                'conditions'  => array_map(function ($c) {
                    return [
                        'attendance_status'  => $c['attendance_status'],
                        'course_type'        => $c['course_type'],
                        'days_after'         => (int)$c['days_after'],
                        'send_time'          => $c['send_time'],
                        'direction'          => $c['direction'],
                        'specific_date'      => $c['specific_date'],
                        'send_once_per_lead' => (int)$c['send_once_per_lead'],
                        'is_active'          => (int)$c['is_active'],
                    ];
                }, $cStmt->fetchAll()),
            ];
            $filename = 'sms-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($tmpl['name'])) . '-' . date('Ymd') . '.json';
            header('Content-Type: application/json');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            echo json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            exit;
        }
        setFlash('error', 'Template not found.');
        header('Location: sms_templates.php'); exit;
    }

    // Handle import
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_template'])) {
        if (empty($_FILES['import_file']['tmp_name'])) {
            setFlash('error', 'No file uploaded.');
        } else {
            $raw  = file_get_contents($_FILES['import_file']['tmp_name']);
            $data = json_decode($raw, true);
            if (!$data || ($data['type'] ?? '') !== 'sms_template') {
                setFlash('error', 'Invalid file — please upload an SMS template export (.json).');
            } else {
                $t    = $data['template'] ?? [];
                $name      = ($t['name'] ?? 'Imported Template') . ' (imported)';
                $slug      = preg_replace('/[^a-z0-9_]+/', '_', strtolower($name));
                $importCat = in_array($t['category'] ?? '', ['forms', 'orders', 'schedule']) ? $t['category'] : 'orders';
                $stmt = $db->prepare("INSERT INTO sms_templates (category, name, slug, body_text, sender_name, is_active) VALUES (?,?,?,?,?,?)");
                $stmt->execute([
                    $importCat,
                    $name,
                    $slug,
                    $t['body_text'] ?? '',
                    $t['sender_name'] ?? '',
                    (int)($t['is_active'] ?? 1),
                ]);
                $newId = (int)$db->lastInsertId();
                foreach (($data['conditions'] ?? []) as $c) {
                    $db->prepare("INSERT INTO sms_conditions (template_id, attendance_status, course_type, days_after, send_time, direction, specific_date, send_once_per_lead, is_active) VALUES (?,?,?,?,?,?,?,?,?)")->execute([
                        $newId,
                        $c['attendance_status'] ?? null,
                        $c['course_type'] ?? null,
                        (int)($c['days_after'] ?? 0),
                        $c['send_time'] ?? '09:00:00',
                        $c['direction'] ?? 'after',
                        $c['specific_date'] ?? null,
                        (int)($c['send_once_per_lead'] ?? 0),
                        (int)($c['is_active'] ?? 1),
                    ]);
                }
                setFlash('success', 'SMS template imported successfully.');
                header('Location: sms_templates.php#templates'); exit;
            }
        }
        header('Location: sms_templates.php#templates'); exit;
    }
}

// ── Page data ──────────────────────────────────────────────────────────────────

$categoryFilter = '';
if (!empty($_GET['cat']) && in_array($_GET['cat'], ['forms', 'orders', 'schedule'])) {
    $categoryFilter = $_GET['cat'];
}

// Templates with condition count and queue stats
if ($categoryFilter) {
    $tStmt = $db->prepare("
        SELECT t.*,
               COUNT(DISTINCT c.id)                                        AS condition_count,
               COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END) AS sent_count,
               COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END) AS pending_count,
               COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END) AS failed_count
        FROM sms_templates t
        LEFT JOIN sms_conditions c ON c.template_id = t.id
        LEFT JOIN sms_queue q      ON q.template_id = t.id
        WHERE t.category = ?
        GROUP BY t.id
        ORDER BY t.is_active DESC, t.name
    ");
    $tStmt->execute([$categoryFilter]);
    $templates = $tStmt->fetchAll();
} else {
    $templates = $db->query("
        SELECT t.*,
               COUNT(DISTINCT c.id)                                        AS condition_count,
               COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END) AS sent_count,
               COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END) AS pending_count,
               COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END) AS failed_count
        FROM sms_templates t
        LEFT JOIN sms_conditions c ON c.template_id = t.id
        LEFT JOIN sms_queue q      ON q.template_id = t.id
        GROUP BY t.id
        ORDER BY t.is_active DESC, t.name
    ")->fetchAll();
}

$stats = $queueSvc->getStats();

// Pending queue (50 most recent)
try {
    $pendingList = $db->query("
        SELECT q.*,
               COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name,
               COALESCE(q.rule_name, '') AS rule_name_col,
               COALESCE(q.trigger_source, q.event_key, 'scheduled') AS src
        FROM sms_queue q
        LEFT JOIN sms_templates t ON t.id = q.template_id
        WHERE q.status = 'pending'
        ORDER BY q.scheduled_at ASC
        LIMIT 50
    ")->fetchAll();
} catch (Throwable $e) {
    $pendingList = $queueSvc->getPendingList(50);
    foreach ($pendingList as &$p) { $p['rule_name_col'] = ''; $p['src'] = 'scheduled'; }
}

// Sent history (50 most recent)
try {
    $sentList = $db->query("
        SELECT q.*,
               COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name,
               COALESCE(q.rule_name, '') AS rule_name_col,
               COALESCE(q.trigger_source, q.event_key, 'scheduled') AS src
        FROM sms_queue q
        LEFT JOIN sms_templates t ON t.id = q.template_id
        WHERE q.status = 'sent'
        ORDER BY q.sent_at DESC
        LIMIT 50
    ")->fetchAll();
} catch (Throwable $e) {
    $sentList = $queueSvc->getSentList(50);
    foreach ($sentList as &$s) { $s['rule_name_col'] = ''; $s['src'] = 'scheduled'; }
}

// Failed (50 most recent)
try {
    $failedList = $db->query("
        SELECT q.*,
               COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name,
               COALESCE(q.rule_name, '') AS rule_name_col
        FROM sms_queue q
        LEFT JOIN sms_templates t ON t.id = q.template_id
        WHERE q.status = 'failed'
        ORDER BY q.created_at DESC
        LIMIT 50
    ")->fetchAll();
} catch (Throwable $e) {
    $failedList = $queueSvc->getFailedList(50);
    foreach ($failedList as &$f) { $f['rule_name_col'] = ''; }
}

renderHeader('SMS Automation', 'sms-automation',
    '<a href="sms_settings.php" class="btn btn-secondary btn-sm" style="display:inline-flex;align-items:center;gap:6px">⚙️ Configuration Settings</a>'
);
?>

<style>
.sms-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:14px;margin-bottom:24px}
.sms-stat{background:var(--white);border:1px solid var(--border);border-radius:12px;padding:16px 18px}
.sms-stat .num{font-size:28px;font-weight:700;color:var(--navy);line-height:1}
.sms-stat .lbl{font-size:12px;color:var(--muted);margin-top:4px}
.tab-stat{cursor:pointer;transition:all .15s;position:relative}
.tab-stat:hover{border-color:var(--teal);box-shadow:0 2px 8px rgba(0,0,0,.08);transform:translateY(-1px)}
.tab-stat.active{border-color:var(--teal)!important;box-shadow:0 0 0 2px rgba(13,148,136,.15)}
.tab-stat.active::after{content:'';display:block;height:3px;background:var(--teal);border-radius:2px;margin-top:8px}
.badge-active{background:#d1fae5;color:#065f46;border:1px solid #6ee7b7}
.badge-inactive{background:#fee2e2;color:#991b1b;border:1px solid #fca5a5}
</style>

<!-- Stats / tab buttons -->
<div class="sms-stats">
  <div class="sms-stat tab-stat" onclick="showTab('pending')" id="tab-pending">
    <div class="num" style="color:var(--warning)"><?= (int)$stats['pending'] ?></div>
    <div class="lbl">Pending in Queue</div>
  </div>
  <div class="sms-stat tab-stat" onclick="showTab('sent')" id="tab-sent">
    <div class="num" style="color:var(--success)"><?= (int)$stats['sent'] ?></div>
    <div class="lbl">SMS Sent</div>
  </div>
  <div class="sms-stat tab-stat" onclick="showTab('failed')" id="tab-failed">
    <div class="num" style="color:var(--danger)"><?= (int)$stats['failed'] ?></div>
    <div class="lbl">Failed</div>
  </div>
  <div class="sms-stat tab-stat" onclick="showTab('templates')" id="tab-templates">
    <div class="num"><?= count($templates) ?></div>
    <div class="lbl">Templates</div>
  </div>
</div>

<!-- SMS Message Preview Modal -->
<div id="sms-preview-modal" style="display:none;position:fixed;inset:0;z-index:1100;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(480px,95vw);display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(0,0,0,.28);overflow:hidden">
    <div style="display:flex;align-items:center;gap:12px;padding:14px 20px;border-bottom:1px solid var(--border);flex-shrink:0;background:linear-gradient(135deg,#0d9488,#0f766e)">
      <div style="flex:1;min-width:0">
        <div id="spm-name" style="font-weight:700;font-size:14px;color:white"></div>
        <div id="spm-to" style="font-size:12px;color:rgba(255,255,255,.75);margin-top:2px"></div>
      </div>
      <span style="font-size:11px;font-weight:600;background:rgba(255,255,255,.2);color:white;padding:3px 8px;border-radius:12px">SMS Preview</span>
      <button onclick="closeSmsPreview()" style="background:rgba(255,255,255,.15);border:none;font-size:18px;cursor:pointer;color:white;line-height:1;padding:4px 8px;border-radius:6px" title="Close">✕</button>
    </div>
    <div style="padding:24px;background:#f1f5f9">
      <!-- Phone mockup -->
      <div style="max-width:320px;margin:0 auto">
        <div style="background:#e8f5e9;border-radius:18px 18px 18px 4px;padding:14px 18px;box-shadow:0 2px 8px rgba(0,0,0,.08);position:relative">
          <div id="spm-body" style="font-size:14px;line-height:1.65;color:#1b1b1b;white-space:pre-wrap;word-break:break-word">Loading…</div>
          <div style="display:flex;justify-content:flex-end;margin-top:8px">
            <span id="spm-chars" style="font-size:10px;color:#6b7280"></span>
          </div>
        </div>
        <div style="margin-top:8px;text-align:right">
          <span style="font-size:11px;color:#9ca3af">✓ Delivered</span>
        </div>
      </div>
    </div>
    <div style="padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end">
      <button onclick="closeSmsPreview()" style="background:var(--teal,#0d9488);color:white;border:none;border-radius:6px;padding:7px 18px;font-size:12px;font-weight:600;cursor:pointer">Close</button>
    </div>
  </div>
</div>

<!-- TAB: Templates -->
<div class="tab-panel" id="panel-templates" style="display:none">
<div class="card" style="background:white">
  <div class="card-header">
    <span class="card-title">SMS Templates (<?= count($templates) ?>)</span>
    <div style="display:flex;gap:8px;align-items:center">
      <!-- Category filter -->
      <div style="display:flex;gap:4px;background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:3px">
        <?php
          $cats = ['' => 'All', 'forms' => 'Forms', 'orders' => 'Orders', 'schedule' => 'Schedule'];
          foreach ($cats as $catVal => $catLabel):
            $active = $categoryFilter === $catVal;
        ?>
          <a href="?<?= $catVal ? 'cat=' . $catVal . '#templates' : '#templates' ?>"
             style="padding:4px 12px;border-radius:6px;font-size:12px;font-weight:600;text-decoration:none;
                    background:<?= $active ? 'white' : 'transparent' ?>;
                    color:<?= $active ? 'var(--teal)' : 'var(--muted)' ?>;
                    box-shadow:<?= $active ? '0 1px 3px rgba(0,0,0,0.1)' : 'none' ?>">
            <?= $catLabel ?>
          </a>
        <?php endforeach; ?>
      </div>
      <?php if ($isAdmin): ?>
        <button type="button" onclick="document.getElementById('sms-import-modal').style.display='flex'"
          class="btn btn-sm" style="background:white;border:1px solid var(--border);color:var(--slate)">Import</button>
        <a href="sms_template_edit.php" class="btn btn-primary btn-sm">+ Add Template</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($templates): ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Template Name</th>
            <th>Category</th>
            <th>Message Preview</th>
            <th>Sender</th>
            <th>Rules</th>
            <th style="text-align:center">Sent</th>
            <th style="text-align:center">Pending</th>
            <th style="text-align:center">Status</th>
            <?php if ($isAdmin): ?><th></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($templates as $t):
            $conditions = $conditionSvc->getConditions((int)$t['id']);

            // Build rule data for the popup (mirrors email_templates.php)
            $ruleData = [];
            foreach ($conditions as $idx => $c) {
              $dir = $c['direction'] ?? 'after';
              $n   = (int)$c['days_after'];
              if ($dir === 'immediate') {
                $timingLabel = 'Immediately'; $showTime = false;
              } elseif ($dir === 'today') {
                $timingLabel = 'On the Day'; $showTime = true;
              } elseif ($dir === 'before') {
                $timingLabel = $n . ' day' . ($n != 1 ? 's' : '') . ' before'; $showTime = true;
              } else {
                $timingLabel = $n == 0 ? 'Same day' : $n . ' day' . ($n != 1 ? 's' : '') . ' after'; $showTime = true;
              }
              $trigger = $timingLabel . ($showTime ? ' @ ' . date('g:i A', strtotime($c['send_time'])) : '');

              $ruleData[] = [
                'index'     => $idx + 1,
                'created'   => !empty($c['created_at']) ? date('d F, Y g:i A', strtotime($c['created_at'])) : '',
                'trigger'   => $trigger,
                'status'    => $c['attendance_status'] ? ucfirst(str_replace('-', ' ', $c['attendance_status'])) : '',
                'course'    => $c['course_type'] ?: '',
                'frequency' => !empty($c['send_once_per_lead']) ? 'Once per lead' : 'Per booking',
                'is_active' => (int)($c['is_active'] ?? 1),
              ];
            }
            $ruleDataJson = htmlspecialchars(json_encode([
              'title'    => $t['name'],
              'category' => $t['category'] ?? 'orders',
              'rules'    => $ruleData,
              'editUrl'  => $isAdmin ? 'sms_template_edit.php?id=' . $t['id'] : null,
            ]), ENT_QUOTES, 'UTF-8');
            $catColors = ['forms' => ['#e0f2fe','#0369a1'], 'orders' => ['#d1fae5','#065f46'], 'schedule' => ['#f3e8ff','#7c3aed']];
            $catLabels = ['forms' => 'Forms', 'orders' => 'Orders', 'schedule' => 'Schedule'];
            $tCat = $t['category'] ?? 'orders';
            [$catBg, $catFg] = $catColors[$tCat] ?? ['#f1f5f9','#64748b'];
          ?>
          <tr>
            <td>
              <strong><?= clean($t['name']) ?></strong><br>
              <small style="color:var(--muted);font-size:11px">
                <?= smsCharCount($t['body_text'])['chars'] ?> chars ·
                <?= smsCharCount($t['body_text'])['parts'] ?> SMS
              </small>
            </td>
            <td>
              <span style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:4px;background:<?= $catBg ?>;color:<?= $catFg ?>">
                <?= $catLabels[$tCat] ?? ucfirst($tCat) ?>
              </span>
            </td>
            <td style="max-width:240px;font-size:12px;color:var(--slate);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
              title="<?= htmlspecialchars($t['body_text']) ?>">
              <?= clean(mb_substr($t['body_text'], 0, 90, 'UTF-8')) ?><?= mb_strlen($t['body_text'], 'UTF-8') > 90 ? '…' : '' ?>
            </td>
            <td><code style="font-size:11px"><?= clean($t['sender_name']) ?></code></td>
            <td>
              <?php if ($conditions): ?>
                <button type="button" class="btn-view-rules" data-rules="<?= $ruleDataJson ?>"
                  style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border:1px solid var(--border);border-radius:6px;background:white;color:var(--slate);cursor:pointer;font-size:12px;font-weight:500">
                  <span style="background:#e1f5ee;color:#0f6e56;font-size:10px;padding:1px 6px;border-radius:3px;font-weight:600"><?= count($conditions) ?></span>
                  View rules
                </button>
              <?php else: ?>
                <span style="color:var(--muted);font-size:12px">No rules</span>
              <?php endif; ?>
            </td>
            <td style="text-align:center">
              <?php if ($t['sent_count'] > 0): ?>
                <span style="color:var(--success);font-weight:600"><?= $t['sent_count'] ?></span>
              <?php else: ?><span style="color:var(--muted)">0</span><?php endif; ?>
            </td>
            <td style="text-align:center">
              <?php if ($t['pending_count'] > 0): ?>
                <span style="color:var(--warning);font-weight:600"><?= $t['pending_count'] ?></span>
              <?php else: ?><span style="color:var(--muted)">0</span><?php endif; ?>
            </td>
            <td style="text-align:center">
              <?php if ($isAdmin): ?>
                <a href="?toggle=<?= $t['id'] ?>" class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"
                  style="cursor:pointer;text-decoration:none"
                  title="Click to <?= $t['is_active'] ? 'deactivate' : 'activate' ?>">
                  <?= $t['is_active'] ? 'Active' : 'Inactive' ?>
                </a>
              <?php else: ?>
                <span class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $t['is_active'] ? 'Active' : 'Inactive' ?></span>
              <?php endif; ?>
            </td>
            <?php if ($isAdmin): ?>
            <td>
              <div style="display:flex;gap:6px">
                <a href="?export=<?= $t['id'] ?>" class="btn btn-sm" style="background:white;border:1px solid var(--border);color:var(--slate)" title="Download this template as JSON">Export</a>
                <a href="sms_template_edit.php?id=<?= $t['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                <a href="?delete=<?= $t['id'] ?>" class="btn btn-danger btn-sm"
                  onclick="return confirm('Delete this template and all its queue entries?')">Delete</a>
              </div>
            </td>
            <?php endif; ?>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- Rules popup -->
    <div id="rules-popup-backdrop" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:1000;align-items:flex-start;justify-content:center;padding:60px 20px;overflow-y:auto">
      <div id="rules-popup" style="background:white;border-radius:12px;width:560px;max-width:100%;box-shadow:0 20px 50px rgba(0,0,0,0.2);overflow:hidden">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--border)">
          <div>
            <div id="rules-popup-title" style="font-weight:600;font-size:15px;color:var(--navy)">Automation rules</div>
            <div id="rules-popup-subtitle" style="font-size:12px;color:var(--muted);margin-top:2px"></div>
          </div>
          <button type="button" onclick="closeRulesPopup()" aria-label="Close"
            style="background:transparent;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 6px;line-height:1">×</button>
        </div>
        <div id="rules-popup-body" style="padding:16px 20px;display:flex;flex-direction:column;gap:12px;max-height:60vh;overflow-y:auto"></div>
        <div style="padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:8px">
          <button type="button" onclick="closeRulesPopup()"
            style="background:transparent;border:1px solid var(--border);border-radius:6px;padding:6px 14px;font-size:12px;cursor:pointer;color:var(--slate)">Close</button>
          <a id="rules-popup-edit" href="#" style="display:none;background:var(--teal);color:white;text-decoration:none;border-radius:6px;padding:6px 14px;font-size:12px;font-weight:600">Edit template</a>
        </div>
      </div>
    </div>

    <script>
    (function () {
      var backdrop = document.getElementById('rules-popup-backdrop');
      var titleEl  = document.getElementById('rules-popup-title');
      var subEl    = document.getElementById('rules-popup-subtitle');
      var bodyEl   = document.getElementById('rules-popup-body');
      var editEl   = document.getElementById('rules-popup-edit');

      function escapeHtml(s) {
        if (s == null) return '';
        return String(s).replace(/[&<>"']/g, function (m) {
          return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[m];
        });
      }

      function row(label, valueHtml) {
        return '<div style="display:grid;grid-template-columns:110px 1fr;gap:8px;font-size:12px;align-items:start">' +
                 '<div style="color:var(--muted)">' + escapeHtml(label) + '</div>' +
                 '<div>' + valueHtml + '</div>' +
               '</div>';
      }

      function pill(text, bg, fg) {
        return '<span style="background:' + bg + ';color:' + fg +
               ';font-size:11px;padding:2px 8px;border-radius:4px;font-weight:600">' +
               escapeHtml(text) + '</span>';
      }

      function renderRule(r, cat) {
        var isActive  = r.is_active !== 0;
        var isLeadCat = (cat === 'forms' || cat === 'orders');
        var dotColor  = isActive ? 'var(--teal)' : '#94a3b8';
        var meta      = r.created
          ? '<span style="font-size:11px;color:var(--muted)">Created ' + escapeHtml(r.created) + '</span>'
          : '<span style="font-size:11px;color:#f59e0b">Not yet saved</span>';
        var statusHtml = r.status
          ? pill(r.status, '#eaf3de', '#173404')
          : '<span style="color:var(--muted);font-size:12px">Any status</span>';
        var courseHtml = r.course
          ? pill(r.course, '#eeedfe', '#26215c')
          : '<span style="color:var(--muted);font-size:12px">Any type</span>';
        var activeHtml = isActive
          ? pill('Active', '#d1fae5', '#065f46')
          : pill('Paused', '#fee2e2', '#991b1b');

        return '<div style="border:1px solid var(--border);border-radius:8px;padding:14px">' +
                 '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">' +
                   '<div style="display:flex;align-items:center;gap:6px">' +
                     '<span style="width:8px;height:8px;border-radius:50%;background:' + dotColor + '"></span>' +
                     '<span style="font-size:12px;color:var(--muted);font-weight:600">Rule ' + r.index + '</span>' +
                   '</div>' + meta +
                 '</div>' +
                 '<div style="display:flex;flex-direction:column;gap:8px">' +
                   row('Trigger',     pill(r.trigger, '#e6f1fb', '#0c447c')) +
                   row('When status', statusHtml) +
                   (isLeadCat ? '' : row('Course type', courseHtml)) +
                   row('Frequency',   '<span style="font-size:12px">' + escapeHtml(r.frequency) + '</span>') +
                   row('Rule status', activeHtml) +
                 '</div>' +
               '</div>';
      }

      function openRulesPopup(data) {
        titleEl.textContent = 'Automation rules';
        var n   = (data.rules || []).length;
        var cat = data.category || 'orders';
        subEl.textContent = data.title + ' · ' + n + ' rule' + (n === 1 ? '' : 's');
        bodyEl.innerHTML = (data.rules || []).map(function(r) { return renderRule(r, cat); }).join('') ||
          '<div style="text-align:center;padding:24px;color:var(--muted);font-size:13px">No rules.</div>';
        if (data.editUrl) { editEl.href = data.editUrl; editEl.style.display = 'inline-block'; }
        else              { editEl.style.display = 'none'; }
        backdrop.style.display = 'flex';
        document.body.style.overflow = 'hidden';
      }

      window.closeRulesPopup = function () {
        backdrop.style.display = 'none';
        document.body.style.overflow = '';
      };

      document.querySelectorAll('.btn-view-rules').forEach(function (btn) {
        btn.addEventListener('click', function () {
          try { openRulesPopup(JSON.parse(btn.getAttribute('data-rules'))); }
          catch (e) { console.error('Bad rule data', e); }
        });
      });

      backdrop.addEventListener('click', function (e) { if (e.target === backdrop) closeRulesPopup(); });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && backdrop.style.display === 'flex') closeRulesPopup();
      });
    })();
    </script>

  <?php else: ?>
    <div class="empty-state">
      <div class="icon">💬</div>
      <h3>No SMS templates yet</h3>
      <?php if ($isAdmin): ?>
        <p style="color:var(--muted);margin-bottom:16px">Create your first automated SMS template to get started.</p>
        <a href="sms_template_edit.php" class="btn btn-primary">+ Add Template</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-templates -->


<!-- TAB: Pending Queue -->
<div class="tab-panel" id="panel-pending">
<div class="card">
  <div class="card-header">
    <span class="card-title">Pending Queue (<?= count($pendingList) ?>)</span>
    <span style="font-size:12px;color:var(--muted)">SMS waiting to be sent on next processor run</span>
  </div>
  <?php if ($pendingList): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Rule</th>
          <th>Message</th>
          <th>Course Date</th>
          <th>Scheduled At</th>
          <th>Trigger</th>
          <th style="width:120px">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pendingList as $q): ?>
        <tr>
          <td>
            <strong><?= clean($q['recipient_name'] ?: '—') ?></strong><br>
            <small style="color:var(--muted)"><?= clean($q['phone_number']) ?></small>
          </td>
          <td style="font-size:12px"><?= clean($q['template_name']) ?></td>
          <td style="font-size:11px;color:var(--slate);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
            title="<?= htmlspecialchars($q['rule_name_col']) ?>">
            <?= $q['rule_name_col'] ? clean($q['rule_name_col']) : '<span style="color:var(--muted)">—</span>' ?>
          </td>
          <td style="max-width:200px;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"
            title="<?= htmlspecialchars($q['rendered_message']) ?>">
            <?= clean(mb_substr($q['rendered_message'], 0, 80, 'UTF-8')) ?>…
          </td>
          <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
            <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00'
              ? date('d F, Y', strtotime($q['course_date']))
              : '<span style="color:var(--muted)">—</span>' ?>
          </td>
          <td style="font-size:12px;white-space:nowrap"><?= clean($q['scheduled_at']) ?></td>
          <td>
            <?php $src = $q['src'] ?? ''; ?>
            <span class="badge" style="font-size:10px;background:<?= $src==='status_change'?'#fdf4ff':'#eff6ff' ?>;color:<?= $src==='status_change'?'#7e22ce':'#1d4ed8' ?>;border:1px solid <?= $src==='status_change'?'#e9d5ff':'#bfdbfe' ?>">
              <?= $src === 'status_change' ? 'Status Change' : 'Scheduled' ?>
            </span>
          </td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap">
              <button type="button" class="btn btn-secondary btn-sm" style="font-size:10px;padding:2px 8px"
                onclick="showSmsPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['recipient_name'] ?: '')) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['phone_number'] . '>')) ?>)">👁 Preview</button>
              <?php if ($isAdmin): ?>
              <button type="button" class="btn btn-danger btn-sm" style="font-size:10px;padding:2px 8px"
                onclick="cancelSms(this, <?= (int)$q['id'] ?>)">Cancel</button>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:10px">✅</div>
      <strong>No SMS pending.</strong><br>
      <span style="font-size:13px">Queue is empty — everything has been sent or nothing matched yet.</span>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-pending -->

<!-- TAB: Sent History -->
<div class="tab-panel" id="panel-sent" style="display:none">
<div class="card">
  <div class="card-header">
    <span class="card-title">Sent History (<?= count($sentList) ?>)</span>
    <div style="display:flex;align-items:center;gap:12px">
      <span style="font-size:12px;color:var(--muted)">Last 50 SMS sent</span>
      <?php if ($isAdmin && (int)$stats['sent'] > 0): ?>
        <form method="POST" style="margin:0">
          <button name="clear_sent" value="1" class="btn btn-danger btn-sm"
            onclick="return confirm('Clear all sent history?')">Clear History</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($sentList): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Rule</th>
          <th>Message</th>
          <th>Course Date</th>
          <th>Sent At</th>
          <th>Trigger</th>
          <th style="width:90px">Preview</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($sentList as $q):
          $sentAt = !empty($q['sent_at']) ? date('d F, Y g:i A', strtotime($q['sent_at'])) : '';
        ?>
        <tr>
          <td>
            <strong><?= clean($q['recipient_name'] ?: '—') ?></strong><br>
            <small style="color:var(--muted)"><?= clean($q['phone_number']) ?></small>
          </td>
          <td style="font-size:12px"><?= clean($q['template_name']) ?></td>
          <td style="font-size:11px;color:var(--slate);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
            title="<?= htmlspecialchars($q['rule_name_col']) ?>">
            <?= $q['rule_name_col'] ? clean($q['rule_name_col']) : '<span style="color:var(--muted)">—</span>' ?>
          </td>
          <td style="max-width:200px;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"
            title="<?= htmlspecialchars($q['rendered_message']) ?>">
            <?= clean(mb_substr($q['rendered_message'], 0, 80, 'UTF-8')) ?>…
          </td>
          <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
            <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00'
              ? date('d F, Y', strtotime($q['course_date']))
              : '<span style="color:var(--muted)">—</span>' ?>
          </td>
          <td style="font-size:12px;white-space:nowrap;color:var(--success);font-weight:600"><?= $sentAt ?></td>
          <td>
            <?php $src = $q['src'] ?? ''; ?>
            <span class="badge" style="font-size:10px;background:<?= $src==='status_change'?'#fdf4ff':'#eff6ff' ?>;color:<?= $src==='status_change'?'#7e22ce':'#1d4ed8' ?>;border:1px solid <?= $src==='status_change'?'#e9d5ff':'#bfdbfe' ?>">
              <?= $src === 'status_change' ? 'Status Change' : 'Scheduled' ?>
            </span>
          </td>
          <td>
            <button type="button" class="btn btn-secondary btn-sm" style="font-size:10px;padding:2px 8px"
              onclick="showSmsPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['recipient_name'] ?: '')) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['phone_number'] . '>')) ?>)">👁 Preview</button>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:10px">📭</div>
      <strong>No SMS sent yet.</strong>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-sent -->

<!-- TAB: Failed -->
<div class="tab-panel" id="panel-failed" style="display:none">
<div class="card">
  <div class="card-header">
    <span class="card-title">Failed SMS</span>
    <?php if ($isAdmin && (int)$stats['failed'] > 0): ?>
      <form method="POST" style="margin:0">
        <button name="clear_failed" value="1" class="btn btn-danger btn-sm"
          onclick="return confirm('Clear all failed entries?')">Clear All Failed</button>
      </form>
    <?php endif; ?>
  </div>
  <?php if ($failedList): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Rule</th>
          <th>Message</th>
          <th>Error</th>
          <th>Attempts</th>
          <th style="width:90px">Preview</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($failedList as $q): ?>
        <tr>
          <td>
            <strong><?= clean($q['recipient_name'] ?: '—') ?></strong><br>
            <small style="color:var(--muted)"><?= clean($q['phone_number']) ?></small>
          </td>
          <td style="font-size:12px"><?= clean($q['template_name']) ?></td>
          <td style="font-size:11px;color:var(--slate);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
            <?= $q['rule_name_col'] ? clean($q['rule_name_col']) : '<span style="color:var(--muted)">—</span>' ?>
          </td>
          <td style="max-width:180px;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"
            title="<?= htmlspecialchars($q['rendered_message'] ?? '') ?>">
            <?= clean(mb_substr($q['rendered_message'] ?? '', 0, 60, 'UTF-8')) ?><?= mb_strlen($q['rendered_message'] ?? '', 'UTF-8') > 60 ? '…' : '' ?>
          </td>
          <td style="font-size:12px;color:var(--danger)"><?= clean($q['error_message'] ?: 'Unknown error') ?></td>
          <td style="font-size:12px;text-align:center"><?= (int)$q['attempts'] ?></td>
          <td>
            <button type="button" class="btn btn-secondary btn-sm" style="font-size:10px;padding:2px 8px"
              onclick="showSmsPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['recipient_name'] ?: '')) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['phone_number'] . '>')) ?>)">👁 Preview</button>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:10px">🎉</div>
      <strong>No failed SMS.</strong>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-failed -->

<script>
function showTab(name) {
  document.querySelectorAll('.tab-panel').forEach(function(p) { p.style.display = 'none'; });
  document.querySelectorAll('.tab-stat').forEach(function(t) { t.classList.remove('active'); });
  var panel = document.getElementById('panel-' + name);
  if (panel) panel.style.display = 'block';
  var tab = document.getElementById('tab-' + name);
  if (tab) tab.classList.add('active');
  location.hash = name;
}
(function() {
  var hash  = location.hash.replace('#','');
  var valid = ['pending','sent','failed','templates'];
  showTab(valid.indexOf(hash) !== -1 ? hash : 'pending');
})();

// SMS Preview modal
function showSmsPreview(queueId, recipientName, toLabel) {
  var modal = document.getElementById('sms-preview-modal');
  document.getElementById('spm-name').textContent = recipientName || 'SMS Preview';
  document.getElementById('spm-to').textContent   = 'To: ' + toLabel;
  document.getElementById('spm-body').textContent  = 'Loading…';
  document.getElementById('spm-chars').textContent = '';
  modal.style.display = 'flex';

  fetch('sms_templates.php?sms_preview=' + queueId)
    .then(function(r) { return r.json(); })
    .then(function(d) {
      var msg = d.rendered_message || '(no message content)';
      document.getElementById('spm-body').textContent = msg;
      var len   = msg.length;
      var parts = len <= 160 ? 1 : Math.ceil(len / 153);
      document.getElementById('spm-chars').textContent = len + ' chars · ' + parts + ' SMS';
    })
    .catch(function() {
      document.getElementById('spm-body').textContent = 'Failed to load preview.';
    });
}

function closeSmsPreview() {
  document.getElementById('sms-preview-modal').style.display = 'none';
  document.getElementById('spm-body').textContent = '';
}

document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') closeSmsPreview();
});
document.getElementById('sms-preview-modal').addEventListener('click', function(e) {
  if (e.target === this) closeSmsPreview();
});

// Cancel pending SMS via AJAX
function cancelSms(btn, queueId) {
  if (!confirm('Cancel this SMS? It will be removed from the queue.')) return;
  btn.disabled = true; btn.textContent = '…';
  fetch('sms_templates.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: 'cancel_queue_item=1&ajax=1&queue_id=' + queueId
  })
  .then(function(r) { return r.json(); })
  .then(function(d) {
    if (d.success && d.cancelled > 0) {
      var row = btn.closest('tr');
      if (row) row.style.display = 'none';
      var countEl = document.querySelector('#tab-pending .num');
      if (countEl) countEl.textContent = Math.max(0, parseInt(countEl.textContent) - 1);
    } else {
      btn.textContent = 'Cancel'; btn.disabled = false;
      alert('Could not cancel — SMS may have already been sent.');
    }
  })
  .catch(function() { btn.textContent = 'Cancel'; btn.disabled = false; });
}
</script>

<!-- Import SMS Template Modal -->
<div id="sms-import-modal" style="display:none;position:fixed;inset:0;z-index:1200;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(460px,95vw);box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--border)">
      <div style="font-weight:600;font-size:15px;color:var(--navy)">Import SMS Template</div>
      <button onclick="document.getElementById('sms-import-modal').style.display='none'"
        style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px">&#x2715;</button>
    </div>
    <form method="POST" enctype="multipart/form-data" style="padding:20px;display:flex;flex-direction:column;gap:16px">
      <p style="font-size:13px;color:var(--slate);margin:0">Upload a previously exported SMS template <code>.json</code> file. A new template will be created — your existing templates are not affected.</p>
      <div>
        <label style="display:block;font-size:13px;font-weight:500;margin-bottom:6px;color:var(--navy)">Template file (.json)</label>
        <input type="file" name="import_file" accept=".json,application/json" required
          style="width:100%;font-size:13px;padding:8px;border:1px solid var(--border);border-radius:6px;background:white;box-sizing:border-box">
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" onclick="document.getElementById('sms-import-modal').style.display='none'"
          style="background:white;border:1px solid var(--border);border-radius:6px;padding:8px 16px;font-size:13px;cursor:pointer;color:var(--slate)">Cancel</button>
        <button type="submit" name="import_template" value="1" class="btn btn-primary" style="font-size:13px">Import</button>
      </div>
    </form>
  </div>
</div>
<script>
document.getElementById('sms-import-modal').addEventListener('click', function(e) { if (e.target === this) this.style.display = 'none'; });
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') document.getElementById('sms-import-modal').style.display = 'none';
});
</script>

<?php renderFooter(); ?>

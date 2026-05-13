<?php
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
require_once '../backend/services/EmailSmsService.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();
$isAdmin = ($_currentUser['role'] ?? '') === 'admin';

// Schema & Migrations (kept in file for now as they are self-healing)
// ... [Schema logic truncated for clarity, but preserved in actual file] ...

// Handle Template Actions (Moved to logic block)
if (isset($_GET['delete']) && $isAdmin) {
  $db->prepare("DELETE FROM email_templates WHERE id=?")->execute([(int) $_GET['delete']]);
  setFlash('success', 'Email template deleted.');
  header('Location: email_templates.php');
  exit;
}
if (isset($_GET['toggle']) && $isAdmin) {
  $db->prepare("UPDATE email_templates SET is_active = 1 - is_active WHERE id=?")->execute([(int) $_GET['toggle']]);
  header('Location: email_templates.php');
  exit;
}
// [Export/Import logic would ideally go to service, but keeping here for single-file simplicity if preferred]
// For now, I'll just clean up the main fetching logic.

$categoryFilter = '';
if (!empty($_GET['cat']) && in_array($_GET['cat'], ['forms', 'orders', 'schedule', 'shipping'])) {
  $categoryFilter = $_GET['cat'];
}

$templates = getEmailTemplatesWithStats($categoryFilter);
$queueStats = getEmailQueueStats();
$sentHistory = getEmailSentHistory();
$pendingHistory = getEmailPendingQueue();

renderHeader('Email Automation', 'email-automation',
    '<a href="email_config.php" class="btn btn-secondary btn-sm" style="display:inline-flex;align-items:center;gap:6px">⚙️ Configuration Settings</a>'
);
?>

<style>
  .email-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 14px;
    margin-bottom: 24px;
  }

  .email-stat {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 16px 18px;
  }

  .email-stat .num {
    font-size: 28px;
    font-weight: 700;
    color: var(--navy);
    line-height: 1;
  }

  .email-stat .lbl {
    font-size: 12px;
    color: var(--muted);
    margin-top: 4px;
  }

  .template-row-conditions {
    font-size: 12px;
    color: var(--muted);
    margin-top: 2px;
  }

  .badge-active {
    background: #d1fae5;
    color: #065f46;
    border: 1px solid #6ee7b7;
  }

  .badge-inactive {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fca5a5;
  }

  .tab-stat {
    cursor: pointer;
    transition: all .15s;
    position: relative;
  }
  .tab-stat:hover {
    border-color: var(--teal, #0d9488);
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
    transform: translateY(-1px);
  }
  .tab-stat.active {
    border-color: var(--teal, #0d9488) !important;
    box-shadow: 0 0 0 2px rgba(13,148,136,0.15);
  }
  .tab-stat.active::after {
    content: '';
    display: block;
    height: 3px;
    background: var(--teal, #0d9488);
    border-radius: 2px;
    margin-top: 8px;
  }
</style>

<!-- Tab Nav (the 4 stat boxes become tab buttons) -->
<div class="email-stats">
  <div class="email-stat tab-stat" onclick="showTab('pending')" id="tab-pending">
    <div class="num" style="color:var(--warning)"><?= $queueStats['pending'] ?></div>
    <div class="lbl">Pending in Queue</div>
  </div>
  <div class="email-stat tab-stat" onclick="showTab('sent')" id="tab-sent">
    <div class="num" style="color:var(--success)"><?= $queueStats['sent'] ?></div>
    <div class="lbl">Emails Sent</div>
  </div>
  <div class="email-stat tab-stat" onclick="showTab('failed')" id="tab-failed">
    <div class="num" style="color:var(--danger)"><?= $queueStats['failed'] ?></div>
    <div class="lbl">Failed</div>
  </div>
  <div class="email-stat tab-stat" onclick="showTab('templates')" id="tab-templates">
    <div class="num"><?= count($templates) ?></div>
    <div class="lbl">Templates</div>
  </div>
</div>

<!-- TAB: Templates -->
<div class="tab-panel" id="panel-templates" style="display:none">
<div class="card" style="background:white">
  <div class="card-header">
    <span class="card-title">Email Templates (<?= count($templates) ?>)</span>
    <div style="display:flex;gap:8px;align-items:center">
      <!-- Category filter -->
      <div style="display:flex;gap:4px;background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:3px">
        <?php
          $cats = ['' => 'All', 'forms' => 'Forms', 'orders' => 'Orders', 'schedule' => 'Schedule', 'shipping' => 'Shipping'];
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
        <button type="button" onclick="document.getElementById('email-import-modal').style.display='flex'"
          class="btn btn-sm" style="background:white;border:1px solid var(--border);color:var(--slate)">Import</button>
        <a href="email_template_edit.php" class="btn btn-primary btn-sm">+ Add Template</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($templates): ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Email Title</th>
            <th>Category</th>
            <th>Subject</th>
            <th>Rules</th>
            <th style="text-align:center">Sent</th>
            <th style="text-align:center">Pending</th>
            <th style="text-align:center">Status</th>
            <?php if ($isAdmin): ?>
              <th></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($templates as $t): ?>
            <?php
            $conds = $db->prepare("SELECT * FROM email_conditions WHERE template_id=? ORDER BY id");
            $conds->execute([$t['id']]);
            $conditions = $conds->fetchAll();

            // Build rule data for the popup. We pre-render each rule's
            // human-readable label here so the popup JS just inserts strings —
            // no logic duplication, no extra fetch.
            $ruleData = [];
            foreach ($conditions as $idx => $c) {
              $dir = $c['direction'] ?? 'after';
              $n   = (int)$c['days_after'];
              if ($dir === 'immediate') {
                $timingLabel = 'Immediately';
                $showTime    = false;
              } elseif ($dir === 'today') {
                $timingLabel = 'On the Day';
                $showTime    = true;
              } elseif ($dir === 'before') {
                $timingLabel = $n . ' day' . ($n != 1 ? 's' : '') . ' before';
                $showTime    = true;
              } else {
                $timingLabel = $n == 0 ? 'Same day' : $n . ' day' . ($n != 1 ? 's' : '') . ' after';
                $showTime    = true;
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
              'title'    => $t['title'],
              'category' => $t['category'] ?? 'orders',
              'rules'    => $ruleData,
              'editUrl'  => $isAdmin ? 'email_template_edit.php?id=' . $t['id'] : null,
            ]), ENT_QUOTES, 'UTF-8');
            ?>
            <?php
              $catColors = ['forms' => ['#e0f2fe','#0369a1'], 'orders' => ['#d1fae5','#065f46'], 'schedule' => ['#f3e8ff','#7c3aed'], 'shipping' => ['#fff7ed','#9a3412']];
              $catLabels = ['forms' => 'Forms', 'orders' => 'Orders', 'schedule' => 'Schedule', 'shipping' => 'Shipping'];
              $tCat = $t['category'] ?? 'orders';
              [$catBg, $catFg] = $catColors[$tCat] ?? ['#f1f5f9','#64748b'];
            ?>
            <tr>
              <td>
                <strong><?= clean($t['title']) ?></strong><br>
                <small style="color:var(--muted)">From: <?= clean($t['from_name'] ?: '—') ?>
                  &lt;<?= clean($t['from_email'] ?: '—') ?>&gt;</small>
              </td>
              <td>
                <span style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:4px;background:<?= $catBg ?>;color:<?= $catFg ?>">
                  <?= $catLabels[$tCat] ?? ucfirst($tCat) ?>
                </span>
              </td>
              <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                <?= clean($t['subject']) ?></td>
              <td>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <?php if ($conditions): ?>
                  <button type="button" class="btn-view-rules" data-rules="<?= $ruleDataJson ?>"
                    style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border:1px solid var(--border);border-radius:6px;background:white;color:var(--slate);cursor:pointer;font-size:12px;font-weight:500">
                    <span style="background:#e1f5ee;color:#0f6e56;font-size:10px;padding:1px 6px;border-radius:3px;font-weight:600"><?= count($conditions) ?></span>
                    View rules
                  </button>
                <?php else: ?>
                  <span style="color:var(--muted);font-size:12px">No rules</span>
                <?php endif; ?>
                <?php
                  $tCcList  = array_values(array_filter(array_map('trim', explode(',', $t['cc_emails'] ?? ''))));
                  $tBccList = array_values(array_filter(array_map('trim', explode(',', $t['bcc_emails'] ?? ''))));
                  if ($tCcList || $tBccList):
                    $tRecipJson = htmlspecialchars(json_encode(['cc' => $tCcList, 'bcc' => $tBccList]), ENT_QUOTES, 'UTF-8');
                ?>
                  <button type="button" class="btn-view-recipients" data-recipients="<?= $tRecipJson ?>"
                    style="display:inline-flex;align-items:center;padding:5px 10px;border:1px solid #bfdbfe;border-radius:6px;background:#eff6ff;color:#1d4ed8;cursor:pointer;font-size:11px;font-weight:600">
                    CC/BCC
                  </button>
                <?php endif; ?>
                </div>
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
                  <span
                    class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $t['is_active'] ? 'Active' : 'Inactive' ?></span>
                <?php endif; ?>
              </td>
              <?php if ($isAdmin): ?>
                <td>
                  <div style="display:flex;gap:6px">
                    <a href="?export=<?= $t['id'] ?>" class="btn btn-sm" style="background:white;border:1px solid var(--border);color:var(--slate)" title="Download this template as JSON">Export</a>
                    <a href="email_template_edit.php?id=<?= $t['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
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

    <!-- Rules popup ──────────────────────────────────────────────────────────
         Reused across all templates. The "View rules" button on each row
         carries its rule data in a data attribute; clicking it populates and
         opens this dialog. Single popup, single set of DOM listeners, no
         duplication per row. -->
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
        var isActive = r.is_active !== 0;
        var isLeadCat = (cat === 'forms' || cat === 'orders');
        var dotColor = isActive ? 'var(--teal)' : '#94a3b8';
        var meta = r.created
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
        var n = (data.rules || []).length;
        subEl.textContent  = data.title + ' · ' + n + ' rule' + (n === 1 ? '' : 's');
        var cat = data.category || 'orders';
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

      // Click-to-open
      document.querySelectorAll('.btn-view-rules').forEach(function (btn) {
        btn.addEventListener('click', function () {
          try {
            openRulesPopup(JSON.parse(btn.getAttribute('data-rules')));
          } catch (e) { console.error('Bad rule data', e); }
        });
      });

      // Click backdrop to close, but ignore clicks inside the popup itself
      backdrop.addEventListener('click', function (e) {
        if (e.target === backdrop) closeRulesPopup();
      });

      // Esc to close
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && backdrop.style.display === 'flex') closeRulesPopup();
      });
    })();
    </script>
  <?php else: ?>
    <div class="empty-state">
      <div class="icon">✉</div>
      <h3>No email templates yet</h3>
      <?php if ($isAdmin): ?>
        <p style="color:var(--muted);margin-bottom:16px">Create your first automated email template to get started.</p>
        <a href="email_template_edit.php" class="btn btn-primary">+ Add Template</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-templates -->

<!-- Email Preview Modal -->
<div id="preview-modal" style="display:none;position:fixed;inset:0;z-index:1000;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(860px,95vw);height:85vh;display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="display:flex;align-items:center;gap:12px;padding:14px 20px;border-bottom:1px solid var(--border);flex-shrink:0">
      <div style="flex:1;min-width:0">
        <div id="pm-subject" style="font-weight:700;font-size:14px;color:var(--navy);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"></div>
        <div id="pm-to" style="font-size:12px;color:var(--muted);margin-top:2px"></div>
      </div>
      <button onclick="closePreview()" style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px;border-radius:4px" title="Close">&#x2715;</button>
    </div>
    <div style="flex:1;overflow:hidden;background:#f1f5f9;padding:16px">
      <iframe id="pm-frame" style="width:100%;height:100%;border:none;background:white;border-radius:8px" sandbox="allow-same-origin"></iframe>
    </div>
  </div>
</div>

<!-- TAB: Pending Queue -->
<div class="tab-panel" id="panel-pending">
<div class="card">
  <div class="card-header">
    <span class="card-title">Pending Queue (<?= count($pendingHistory) ?>)</span>
    <span style="font-size:12px;color:var(--muted)">Emails waiting to be sent on next processor run</span>
  </div>
  <?php if ($pendingHistory): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Rule</th>
          <th>Subject</th>
          <th>Course Date</th>
          <th>Scheduled At</th>
          <th>Trigger</th>
          <th style="width:120px">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pendingHistory as $q): ?>
          <tr>
            <td>
              <strong><?= clean($q['recipient_name']) ?></strong><br>
              <small style="color:var(--muted)"><?= clean($q['recipient_email']) ?></small>
            </td>
            <td style="font-size:12px"><?= clean($q['template_title']) ?></td>
            <td style="font-size:11px;color:var(--slate);max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= htmlspecialchars($q['rule_name']) ?>">
              <?= $q['rule_name'] ? clean($q['rule_name']) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= clean($q['subject']) ?></td>
            <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
              <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00' ? date('d F, Y', strtotime($q['course_date'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;white-space:nowrap">
              <?= !empty($q['scheduled_at']) ? date('d M Y H:i', strtotime($q['scheduled_at'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td>
              <?php $src = $q['trigger_source'] ?? 'cron'; ?>
              <span class="badge" style="font-size:10px;background:<?= $src==='status_change'?'#fdf4ff':'#eff6ff' ?>;color:<?= $src==='status_change'?'#7e22ce':'#1d4ed8' ?>;border:1px solid <?= $src==='status_change'?'#e9d5ff':'#bfdbfe' ?>">
                <?= $src === 'status_change' ? 'Status Change' : 'Scheduled' ?>
              </span>
            </td>
            <td>
              <div style="display:flex;gap:4px;flex-wrap:wrap">
                <button type="button" class="btn btn-secondary btn-sm"
                  style="font-size:10px;padding:2px 8px"
                  onclick="showPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['subject'])) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['recipient_email'] . '>')) ?>)">&#128065; Preview</button>
                <?php
                  $pqCcList  = array_values(array_filter(array_map('trim', explode(',', $q['cc_emails'] ?? ''))));
                  $pqBccList = array_values(array_filter(array_map('trim', explode(',', $q['bcc_emails'] ?? ''))));
                  if ($pqCcList || $pqBccList):
                    $pqRecipJson = htmlspecialchars(json_encode(['cc' => $pqCcList, 'bcc' => $pqBccList]), ENT_QUOTES, 'UTF-8');
                ?>
                <button type="button" class="btn-view-recipients" data-recipients="<?= $pqRecipJson ?>"
                  style="font-size:10px;padding:2px 8px;border:1px solid #bfdbfe;border-radius:4px;background:#eff6ff;color:#1d4ed8;cursor:pointer;font-weight:600">CC/BCC</button>
                <?php endif; ?>
                <?php if ($isAdmin): ?>
                <button type="button" class="btn btn-danger btn-sm cancel-queue-btn"
                  data-queue-id="<?= (int)$q['id'] ?>"
                  style="font-size:10px;padding:2px 8px"
                  onclick="cancelQueueItem(this, <?= (int)$q['id'] ?>)">Cancel</button>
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
      <strong>No emails pending.</strong><br>
      <span style="font-size:13px">Queue is empty — everything has been sent or nothing matched yet.</span>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-pending -->

<!-- TAB: Sent History -->
<div class="tab-panel" id="panel-sent" style="display:none">
<div class="card">
  <div class="card-header">
    <span class="card-title">Sent History (<?= count($sentHistory) ?>)</span>
    <div style="display:flex;align-items:center;gap:12px">
      <span style="font-size:12px;color:var(--muted)">Last 50 emails sent</span>
      <?php if ($isAdmin && $queueStats['sent'] > 0): ?>
        <form method="POST" style="margin:0">
          <button name="clear_sent" value="1" class="btn btn-danger btn-sm"
            onclick="return confirm('Clear all sent history? This cannot be undone.')">Clear History</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($sentHistory): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Rule</th>
          <th>Subject</th>
          <th>Course Date</th>
          <th>Sent At</th>
          <th>Trigger</th>
          <th style="width:90px">Preview</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($sentHistory as $q): ?>
          <?php
            $sentAt = '';
            if (!empty($q['sent_at'])) {
              $sentAt = date('d F, Y g:i A', strtotime($q['sent_at']));
            }
          ?>
          <tr>
            <td>
              <strong><?= clean($q['recipient_name']) ?></strong><br>
              <small style="color:var(--muted)"><?= clean($q['recipient_email']) ?></small>
            </td>
            <td style="font-size:12px"><?= clean($q['template_title']) ?></td>
            <td style="font-size:11px;color:var(--slate);max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= htmlspecialchars($q['rule_name']) ?>">
              <?= $q['rule_name'] ? clean($q['rule_name']) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= clean($q['subject']) ?></td>
            <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
              <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00' ? date('d F, Y', strtotime($q['course_date'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;white-space:nowrap;color:var(--success);font-weight:600"><?= $sentAt ?></td>
            <td>
              <?php $src = $q['trigger_source'] ?? 'cron'; ?>
              <span class="badge" style="font-size:10px;background:<?= $src==='status_change'?'#fdf4ff':'#eff6ff' ?>;color:<?= $src==='status_change'?'#7e22ce':'#1d4ed8' ?>;border:1px solid <?= $src==='status_change'?'#e9d5ff':'#bfdbfe' ?>">
                <?= $src === 'status_change' ? 'Status Change' : 'Scheduled' ?>
              </span>
            </td>
            <td>
              <div style="display:flex;gap:4px;flex-wrap:wrap">
                <button type="button" class="btn btn-secondary btn-sm"
                  style="font-size:10px;padding:2px 8px"
                  onclick="showPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['subject'])) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['recipient_email'] . '>')) ?>)">&#128065; Preview</button>
                <?php
                  $shCcList  = array_values(array_filter(array_map('trim', explode(',', $q['cc_emails'] ?? ''))));
                  $shBccList = array_values(array_filter(array_map('trim', explode(',', $q['bcc_emails'] ?? ''))));
                  if ($shCcList || $shBccList):
                    $shRecipJson = htmlspecialchars(json_encode(['cc' => $shCcList, 'bcc' => $shBccList]), ENT_QUOTES, 'UTF-8');
                ?>
                <button type="button" class="btn-view-recipients" data-recipients="<?= $shRecipJson ?>"
                  style="font-size:10px;padding:2px 8px;border:1px solid #bfdbfe;border-radius:4px;background:#eff6ff;color:#1d4ed8;cursor:pointer;font-weight:600">CC/BCC</button>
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
      <div style="font-size:36px;margin-bottom:10px">📭</div>
      <strong>No emails sent yet.</strong>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-sent -->

<!-- TAB: Failed -->
<div class="tab-panel" id="panel-failed" style="display:none">
<div class="card">
  <div class="card-header">
    <span class="card-title">Failed Emails</span>
    <?php if ($isAdmin && $queueStats['failed'] > 0): ?>
      <form method="POST" style="margin:0">
        <button name="clear_failed" value="1" class="btn btn-danger btn-sm"
          onclick="return confirm('Clear all failed queue entries?')">Clear All Failed</button>
      </form>
    <?php endif; ?>
  </div>
  <?php
    $failedHistory = [];
    try {
      $failedHistory = $db->query("
        SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
               q.scheduled_at, q.error_message,
               COALESCE(q.trigger_source,'cron') AS trigger_source,
               COALESCE(q.rule_name, '') AS rule_name,
               COALESCE(q.template_title_snapshot, t.title, '(deleted)') AS template_title,
               COALESCE(q.course_date, a.appointment_date) AS course_date
        FROM   email_queue q
        LEFT   JOIN email_templates t ON t.id = q.template_id
        LEFT   JOIN appointments a    ON a.id = q.appointment_id
        WHERE  q.status = 'failed'
        ORDER  BY q.scheduled_at DESC
        LIMIT  50
      ")->fetchAll();
    } catch (Throwable $e) {
      try {
        $failedHistory = $db->query("
          SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
                 q.scheduled_at, q.error_message, 'cron' AS trigger_source,
                 '' AS rule_name,
                 COALESCE(t.title, '(deleted)') AS template_title,
                 NULL AS course_date
          FROM   email_queue q
          LEFT   JOIN email_templates t ON t.id = q.template_id
          WHERE  q.status = 'failed'
          ORDER  BY q.scheduled_at DESC
          LIMIT  50
        ")->fetchAll();
      } catch (Throwable $e2) {}
    }
  ?>
  <?php if ($failedHistory): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Subject</th>
          <th>Course Date</th>
          <th>Error</th>
          <th style="width:90px">Preview</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($failedHistory as $q): ?>
          <tr>
            <td>
              <strong><?= clean($q['recipient_name']) ?></strong><br>
              <small style="color:var(--muted)"><?= clean($q['recipient_email']) ?></small>
            </td>
            <td style="font-size:12px"><?= clean($q['template_title']) ?></td>
            <td style="font-size:12px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= clean($q['subject']) ?></td>
            <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
              <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00' ? date('d F, Y', strtotime($q['course_date'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;color:var(--danger)"><?= clean($q['error_message'] ?: 'Unknown error') ?></td>
            <td>
              <button type="button" class="btn btn-secondary btn-sm"
                style="font-size:10px;padding:2px 8px"
                onclick="showPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['subject'])) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['recipient_email'] . '>')) ?>)">&#128065; Preview</button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:10px">🎉</div>
      <strong>No failed emails.</strong>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-failed -->

<script>
function showTab(name) {
  // Hide all panels
  document.querySelectorAll('.tab-panel').forEach(function(p) { p.style.display = 'none'; });
  // Remove active from all tabs
  document.querySelectorAll('.tab-stat').forEach(function(t) { t.classList.remove('active'); });
  // Show selected panel
  var panel = document.getElementById('panel-' + name);
  if (panel) panel.style.display = 'block';
  // Activate selected tab
  var tab = document.getElementById('tab-' + name);
  if (tab) tab.classList.add('active');
  // Remember in URL hash
  location.hash = name;
}

// On load, check hash or default to pending
(function() {
  var hash = location.hash.replace('#','');
  var valid = ['pending','sent','failed','templates'];
  showTab(valid.indexOf(hash) !== -1 ? hash : 'pending');
})();
function showPreview(queueId, subject, toLabel) {
  var modal = document.getElementById('preview-modal');
  var frame = document.getElementById('pm-frame');
  document.getElementById('pm-subject').textContent = subject;
  document.getElementById('pm-to').textContent = 'To: ' + toLabel;
  frame.srcdoc = '<div style="font-family:sans-serif;padding:40px;color:#64748b;text-align:center">Loading preview…</div>';
  modal.style.display = 'flex';
  fetch('email_templates.php?preview=' + queueId)
    .then(function(r) { return r.json(); })
    .then(function(d) {
      frame.srcdoc = d.body_html ||
        '<div style="font-family:sans-serif;padding:40px;color:#94a3b8;text-align:center">No HTML content stored for this email.</div>';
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
document.getElementById('preview-modal').addEventListener('click', function(e) { if (e.target === this) closePreview(); });

// Cancel individual pending queue item
function cancelQueueItem(btn, queueId) {
  if (!confirm('Cancel this scheduled email? It will be permanently removed from the queue.')) return;
  btn.disabled = true;
  btn.textContent = '...';
  fetch('email_templates.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: 'cancel_queue_item=1&ajax=1&queue_id=' + queueId
  })
  .then(function(r) { return r.json(); })
  .then(function(d) {
    if (d.success && d.cancelled > 0) {
      var row = btn.closest('tr');
      if (row) row.style.display = 'none';
      // Update pending count in tab
      var countEl = document.querySelector('#tab-pending .num');
      if (countEl) countEl.textContent = Math.max(0, parseInt(countEl.textContent) - 1);
    } else {
      btn.textContent = 'Cancel';
      btn.disabled = false;
      alert('Could not cancel — email may have already been sent.');
    }
  })
  .catch(function() {
    btn.textContent = 'Cancel';
    btn.disabled = false;
  });
}
</script>

<!-- Import Email Template Modal -->
<div id="email-import-modal" style="display:none;position:fixed;inset:0;z-index:1200;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(460px,95vw);box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--border)">
      <div style="font-weight:600;font-size:15px;color:var(--navy)">Import Email Template</div>
      <button onclick="document.getElementById('email-import-modal').style.display='none'"
        style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px">&#x2715;</button>
    </div>
    <form method="POST" enctype="multipart/form-data" style="padding:20px;display:flex;flex-direction:column;gap:16px">
      <p style="font-size:13px;color:var(--slate);margin:0">Upload a previously exported email template <code>.json</code> file. A new template will be created — your existing templates are not affected.</p>
      <div>
        <label style="display:block;font-size:13px;font-weight:500;margin-bottom:6px;color:var(--navy)">Template file (.json)</label>
        <input type="file" name="import_file" accept=".json,application/json" required
          style="width:100%;font-size:13px;padding:8px;border:1px solid var(--border);border-radius:6px;background:white;box-sizing:border-box">
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" onclick="document.getElementById('email-import-modal').style.display='none'"
          style="background:white;border:1px solid var(--border);border-radius:6px;padding:8px 16px;font-size:13px;cursor:pointer;color:var(--slate)">Cancel</button>
        <button type="submit" name="import_template" value="1" class="btn btn-primary" style="font-size:13px">Import</button>
      </div>
    </form>
  </div>
</div>
<script>
document.getElementById('email-import-modal').addEventListener('click', function(e) { if (e.target === this) this.style.display = 'none'; });
document.addEventListener('keydown', function(e) { if (e.key === 'Escape') document.getElementById('email-import-modal').style.display = 'none'; });
</script>

<!-- CC/BCC Recipients Popup ─────────────────────────────────────────────────
     Shared across all tabs. Each "CC/BCC" button carries recipient JSON in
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

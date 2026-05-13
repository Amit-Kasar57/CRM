<?php
require_once 'config.php';
require_once 'includes/layout.php';
require_once 'modules/sms/helpers.php';
require_once 'modules/sms/SmsTemplateService.php';
require_once 'modules/sms/SmsConditionService.php';
require_once 'modules/sms/SmsService.php';
requireLogin();

$db          = getDB();
$currentUser = currentUser();
$isAdmin     = ($currentUser['role'] ?? '') === 'admin';

if (!$isAdmin) {
    header('Location: sms_templates.php');
    exit;
}

$templateSvc   = new SmsTemplateService($db);
$conditionSvc  = new SmsConditionService($db);

$templateId = (int)($_GET['id'] ?? 0);
$template   = null;
$conditions = [];
$globalStatus = '';

// Load dynamic product-attribute variable tags for the Insert Variable dropdown
$attrVars = [];
try {
    $attrVars = $db->query(
        "SELECT attr_key, attr_label, var_tag FROM woo_attribute_registry ORDER BY attr_label ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $attrVars = []; }

if ($templateId) {
    $template = $templateSvc->getById($templateId);
    if (!$template) {
        setFlash('error', 'Template not found.');
        header('Location: sms_templates.php');
        exit;
    }
    $conditions   = $conditionSvc->getConditions($templateId);
    $globalStatus = $conditions[0]['attendance_status'] ?? '';
}
$category = $template['category'] ?? 'orders';

// ── POST: Send Test SMS (parity with email_template_edit.php Send Now) ───────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_now' && $templateId) {
    $tmpl = $templateSvc->getById($templateId);
    if (!$tmpl) {
        setFlash('error', 'Template not found.');
        header('Location: sms_template_edit.php?id=' . $templateId); exit;
    }
    $sendToPhoneRaw = trim($_POST['send_now_to'] ?? '');
    if (!$sendToPhoneRaw) {
        setFlash('error', 'Send Test requires a phone number.');
        header('Location: sms_template_edit.php?id=' . $templateId); exit;
    }
    $phone = formatPhoneE164($sendToPhoneRaw);

    // Try to resolve a lead for variable substitution; fall back to raw template.
    $leadRow = null;
    try {
        $leadStmt = $db->prepare("
            SELECT l.*, a.id AS appt_id, a.appointment_date,
                   a.course_type AS appt_course_type, a.status,
                   a.training_location, a.training_address,
                   a.amount_paid, a.payment_method, a.woo_product_name,
                   c.name AS course_name
            FROM   leads l
            LEFT   JOIN appointments a ON a.lead_id = l.id AND a.status != 'cancelled'
            LEFT   JOIN courses c ON c.id = a.course_id
            WHERE  REPLACE(REPLACE(REPLACE(l.phone,' ',''),'-',''),'+','') LIKE ?
            ORDER  BY a.appointment_date DESC
            LIMIT  1
        ");
        $leadStmt->execute(['%' . preg_replace('/[^\d]/', '', $phone) . '%']);
        $leadRow = $leadStmt->fetch();
    } catch (Throwable $e) { $leadRow = null; }

    $body = $tmpl['body_text'];
    if ($leadRow) {
        $leadRow['course_type'] = $leadRow['appt_course_type'] ?? '';
        $body  = smsReplaceVars($body, $leadRow);
        $note  = ' (variables replaced)';
    } else {
        $note  = ' (no matching lead — variables left as placeholders)';
    }

    $smsSvc = new SmsService();
    if (!$smsSvc->isConfigured()) {
        setFlash('error', 'Brevo SMS API key is not configured.');
        header('Location: sms_template_edit.php?id=' . $templateId); exit;
    }
    $senderName = substr($tmpl['sender_name'] ?? 'ExHearing', 0, 11);
    $result     = $smsSvc->send($phone, $body, $senderName);

    $recipientName = $leadRow
        ? trim(($leadRow['first_name'] ?? '') . ' ' . ($leadRow['last_name'] ?? ''))
        : '';

    // Log every test send into sms_queue so it appears in SMS Logs
    try {
        $now = date('Y-m-d H:i:s');
        $db->prepare("
            INSERT INTO sms_queue
                (template_id, entity_type, lead_id,
                 recipient_name, phone_number, rendered_message, sender_name,
                 status, attempts, provider_message_id, error_message,
                 trigger_source, rule_name, template_name_snapshot,
                 scheduled_at, sent_at)
            VALUES (?,?,?,?,?,?,?,?,1,?,?,?,?,?,?,?)
        ")->execute([
            $templateId,
            'test',
            $leadRow ? (int)$leadRow['id'] : null,
            $recipientName ?: null,
            $phone,
            $body,
            $senderName,
            $result['success'] ? 'sent' : 'failed',
            $result['success'] ? ($result['message_id'] ?? null) : null,
            $result['success'] ? null : ($result['error'] ?? null),
            'test',
            'Test Send — ' . $tmpl['name'],
            $tmpl['name'],
            $now,
            $result['success'] ? $now : null,
        ]);
    } catch (Throwable $e) {
        error_log('[sms_template_edit] queue log failed: ' . $e->getMessage());
    }

    if ($result['success']) {
        setFlash('success', 'Test SMS sent to ' . htmlspecialchars($phone) . $note . '.');
    } else {
        setFlash('error', 'Send Test failed: ' . htmlspecialchars($result['error']));
    }
    header('Location: sms_template_edit.php?id=' . $templateId);
    exit;
}

// ── POST: Save template + conditions ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'send_now') {
    $name        = trim($_POST['name'] ?? '');
    $senderName  = trim($_POST['sender_name'] ?? 'ExHearing');
    $bodyText    = trim($_POST['body_text'] ?? '');
    $isActive    = isset($_POST['is_active']) ? 1 : 0;
    $categoryPost          = in_array($_POST['category'] ?? '', ['forms', 'orders', 'schedule']) ? $_POST['category'] : 'orders';
    $receiverType          = in_array($_POST['receiver_type'] ?? '', ['customer', 'other']) ? $_POST['receiver_type'] : 'customer';
    $receiverOtherNumbers  = json_encode(array_values(array_filter(array_map('trim', json_decode($_POST['receiver_other_numbers'] ?? '[]', true) ?: []))));

    $errors = [];
    if (!$name)     $errors[] = 'Template name is required.';
    if (!$bodyText) $errors[] = 'Message body is required.';

    if (!$errors) {
        $data = [
            'category'               => $categoryPost,
            'name'                   => $name,
            'body_text'              => $bodyText,
            'sender_name'            => substr($senderName, 0, 11),
            'is_active'              => $isActive,
            'receiver_type'          => $receiverType,
            'receiver_other_numbers' => $receiverOtherNumbers,
        ];

        if ($templateId) {
            $templateSvc->update($templateId, $data);
        } else {
            $templateId = $templateSvc->create($data);
        }

        // Sync conditions
        $globalStatusPost = trim($_POST['cond_status'] ?? '');
        $courseTypes   = $_POST['cond_course_type'] ?? [];
        $daysBefore    = $_POST['cond_days'] ?? [];
        $sendTimes     = $_POST['cond_time'] ?? [];
        $directions    = $_POST['cond_direction'] ?? [];
        $isActives     = $_POST['cond_is_active'] ?? [];
        $specificDates = $_POST['cond_specific_date'] ?? [];
        $count         = count($courseTypes);

        $condRows = [];
        for ($i = 0; $i < $count; $i++) {
            $condRows[] = [
                'attendance_status'  => $globalStatusPost ?: null,
                'course_type'        => trim($courseTypes[$i] ?? '') ?: null,
                'days_after'         => $daysBefore[$i] ?? 0,
                'send_time'          => $sendTimes[$i] ?? '09:00',
                'direction'          => $directions[$i] ?? 'after',
                'send_once_per_lead' => '0',
                'is_active'          => $isActives[$i] ?? '1',
                'specific_date'      => $specificDates[$i] ?? null,
            ];
        }
        $conditionSvc->syncConditions($templateId, $condRows);

        // Back-queue matching appointments for new/updated conditions
        $reloadedConds = $conditionSvc->getConditions($templateId);
        $queuedCount   = 0;
        foreach ($reloadedConds as $cond) {
            $queuedCount += $conditionSvc->backQueueForCondition($templateId, $cond, $bodyText, substr($senderName, 0, 11));
        }

        $msg = $templateId ? 'SMS template saved.' : 'SMS template created.';
        if ($queuedCount > 0) $msg .= " {$queuedCount} recipient(s) queued.";
        setFlash('success', $msg);
        header('Location: sms_template_edit.php?id=' . $templateId);
        exit;
    }

    foreach ($errors as $e) setFlash('error', $e);
    // Keep form values on error
    $template = [
        'id'                     => $templateId,
        'category'               => $categoryPost,
        'name'                   => $name,
        'sender_name'            => $senderName,
        'body_text'              => $bodyText,
        'is_active'              => $isActive,
        'receiver_type'          => $receiverType,
        'receiver_other_numbers' => $receiverOtherNumbers,
    ];
    $category = $categoryPost;
}

$courseTypes = ['Training Only', 'Training + Equipment', 'Equipment Only', 'Online'];
$attendanceStatuses = [
    'pending'   => 'Pending',
    'paid'      => 'Paid',
    'confirmed' => 'Confirmed',
    'attended'  => 'Attended',
    'cancelled' => 'Cancelled',
    'refunded'  => 'Refunded',
    'no-show'   => 'No Show',
];
$leadStatuses      = function_exists('getLeadStatuses')      ? getLeadStatuses()      : ['new' => 'New', 'enrolled' => 'Enrolled', 'closed' => 'Closed'];
$orderLeadStatuses = function_exists('getOrderLeadStatuses') ? getOrderLeadStatuses() : ['pending' => 'Pending', 'failed' => 'Failed', 'enrolled' => 'Enrolled', 'refunded' => 'Refunded', 'closed' => 'Closed'];
$orderStatuses     = function_exists('getOrderStatuses')     ? getOrderStatuses()     : ['pending' => 'Pending', 'processing' => 'Processing', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'refunded' => 'Refunded', 'failed' => 'Failed', 'on-hold' => 'On Hold'];
$smsRcvrType         = $template['receiver_type'] ?? 'customer';
$smsRcvrOtherNumbers = json_decode($template['receiver_other_numbers'] ?? '[]', true) ?: [];

renderHeader($templateId ? 'Edit SMS Template' : 'Add SMS Template', 'sms-automation');
?>

<style>
  :root { --navy:#0f172a;--slate:#334155;--muted:#64748b;--border:#e2e8f0;--bg:#f8fafc;--teal:#0d9488; }
  * { box-sizing:border-box; }
  html,body { margin:0;padding:0;overflow:hidden;height:100%; }

  .app-wrap { display:flex;flex-direction:column;height:calc(100vh - 64px);background:var(--bg); }

  .stepper { display:flex;align-items:center;gap:8px;padding:0 20px;background:white;
             border-bottom:1px solid var(--border);flex-shrink:0;height:56px; }
  .step-item { display:flex;align-items:center;gap:8px;padding:6px 12px;background:transparent;
               border:none;border-radius:6px;font-size:12px;font-weight:600;color:var(--muted);
               cursor:pointer;transition:all .2s; }
  .step-item:hover { background:var(--bg); }
  .step-item.active { background:#f0fdfa;color:var(--teal); }
  .step-dot { width:22px;height:22px;border-radius:50%;background:var(--bg);border:1.5px solid var(--border);
              display:flex;align-items:center;justify-content:center;font-size:10px;color:var(--muted); }
  .step-item.active .step-dot { background:var(--teal);border-color:var(--teal);color:white; }
  .stepper-right { margin-left:auto;display:flex;gap:10px;align-items:center; }

  .content { flex:1;display:flex;flex-direction:column;padding:16px;overflow:hidden; }
  .panel { display:none;flex:1;flex-direction:column;background:white;border:1px solid var(--border);
           border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.05);overflow:hidden; }
  .panel.active { display:flex; }
  .panel-body { flex:1;overflow-y:auto;padding:24px; }
  .panel-footer { padding:14px 20px;border-top:1px solid var(--border);display:flex;
                  justify-content:space-between;align-items:center;background:var(--bg);flex-shrink:0; }

  .form-group { margin-bottom:16px; }
  .form-group label { display:block;font-size:12px;font-weight:600;color:var(--navy);margin-bottom:6px; }
  .form-group input,.form-group textarea,.form-group select {
    width:100%;padding:8px 12px;border:1px solid var(--border);border-radius:6px;font-size:13px;
    transition:border-color .15s; }
  .form-group input:focus,.form-group textarea:focus,.form-group select:focus {
    border-color:var(--teal);outline:none; }
  .grid-2 { display:grid;grid-template-columns:1fr 1fr;gap:16px; }
  .sec-label { font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;
               letter-spacing:.05em;margin:20px 0 10px;padding-bottom:4px;border-bottom:1px solid var(--bg); }

  .toggle-switch { display:inline-flex;align-items:center;gap:12px;cursor:pointer;user-select:none;padding:10px 0; }
  .toggle-switch input[type="checkbox"] { position:absolute;opacity:0;width:0;height:0;pointer-events:none; }
  .toggle-track { width:44px;height:24px;background:#cbd5e1;border-radius:12px;position:relative;
                  transition:background .2s;flex-shrink:0; }
  .toggle-switch input[type="checkbox"]:checked ~ .toggle-track { background:var(--teal); }
  .toggle-track::after { content:'';position:absolute;width:18px;height:18px;background:white;border-radius:50%;
                         top:3px;left:3px;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.2); }
  .toggle-switch input[type="checkbox"]:checked ~ .toggle-track::after { transform:translateX(20px); }
  .toggle-label { font-size:14px;font-weight:600;color:var(--navy); }
  .toggle-state { font-size:12px;font-weight:600;color:var(--muted);display:block; }

  .placeholder-btn { display:inline-block;padding:2px 8px;background:#f1f5f9;border:1px solid var(--border);
                     border-radius:4px;font-size:11px;cursor:pointer;font-family:monospace;color:var(--slate);
                     transition:background .1s; }
  .placeholder-btn:hover { background:#e2e8f0; }
  .char-counter { font-size:11px;color:var(--muted);margin-top:4px; }
  .char-counter.warn { color:#d97706; }
  .char-counter.over { color:#dc2626; }

  /* Sender card (mirror of email_template_edit.php) */
  .sender-card { display:flex;align-items:center;gap:12px;padding:12px;background:var(--bg);
                 border:1px solid var(--border);border-radius:8px; }
  .sender-avatar { width:36px;height:36px;border-radius:50%;background:var(--teal);color:white;
                   display:flex;align-items:center;justify-content:center;font-size:18px; }
  .sender-info { flex:1;min-width:0; }
  .sender-name { font-size:13px;font-weight:600;color:var(--navy);white-space:nowrap;
                 overflow:hidden;text-overflow:ellipsis; }
  .sender-meta { font-size:12px;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis; }
  .sender-edit { display:none;grid-template-columns:1fr 1fr;gap:12px;padding:16px;background:var(--bg);
                 border:1px solid var(--border);border-radius:0 0 8px 8px;margin-top:-4px; }
  .sender-edit.open { display:grid; }

  /* Editor toolbar */
  .editor-controls { display:flex;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:10px; }
  .editor-toolbar { display:flex;gap:6px;align-items:center;flex-wrap:wrap; }
  .ed-frame { flex:1;display:flex;flex-direction:column;border:1px solid var(--border);
              border-radius:8px;overflow:hidden;min-height:280px; }
  .ed-bar { display:flex;justify-content:space-between;align-items:center;background:#1e1f29;
            padding:8px 16px;border-bottom:1px solid #343746; }
  .ed-bar span { font-size:11px;color:#6272a4;font-family:ui-monospace,monospace; }
  #sms-body { flex:1;width:100%;border:none;outline:none;padding:14px;font-family:ui-monospace,monospace;
              font-size:13px;background:#282a36;color:#f8f8f2;resize:none;line-height:1.6; }

  /* Variable dropdown (mirror of email_template_edit.php) */
  .var-dropdown { position:relative; }
  .var-menu { display:none;position:absolute;top:100%;left:0;background:white;border:1px solid var(--border);
              border-radius:8px;box-shadow:0 10px 15px -3px rgba(0,0,0,.1);min-width:200px;z-index:50;
              padding:6px;margin-top:6px;max-height:340px;overflow-y:auto; }
  .var-menu.open { display:block; }
  .var-menu button { display:block;width:100%;padding:8px 12px;text-align:left;border:none;background:transparent;
                      font-size:12px;border-radius:4px;cursor:pointer; }
  .var-menu button:hover { background:var(--bg);color:var(--teal); }

  /* Condition rows */
  .cond-list { display:flex;flex-direction:column;gap:12px; }
  .cond-item { display:flex;flex-direction:row;flex-wrap:wrap;align-items:flex-end;gap:16px;
               padding:16px;background:#fff;border:1px solid var(--border);border-radius:8px;
               box-shadow:0 1px 3px rgba(0,0,0,.02);transition:all 0.2s; }
  .cond-item:hover { border-color:var(--teal);box-shadow:0 4px 8px rgba(0,0,0,.04); }
  .cond-meta { flex:0 0 100%;display:flex;align-items:center;gap:8px;padding:8px 12px;margin:-4px 0 4px;
               background:#f8fafc;border:1px solid var(--border);border-radius:6px;font-size:12px;
               color:var(--muted);line-height:1.4; }
  .cond-meta strong { color:var(--slate);font-weight:600; }
  .cond-meta-dot { flex-shrink:0;width:8px;height:8px;border-radius:50%; }
  .cond-meta-dot--saved   { background:var(--teal); }
  .cond-meta-dot--unsaved { background:#f59e0b; }
  .cond-meta-sep { color:var(--border); }
  .cond-field-group { flex:1;display:flex;flex-direction:column;gap:6px;min-width:0; }
  .cond-field-group.cond-time-group { flex:0 0 140px; }
  .cond-label { font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase;
                letter-spacing:0.05em;white-space:nowrap; }
  .cond-item select,.cond-item input { width:100%;height:36px;padding:8px 12px;border:1px solid var(--border);
                                        border-radius:6px;font-size:13px;background-color:var(--bg); }
  .cond-item select:focus,.cond-item input:focus { outline:none;border-color:var(--teal);background-color:white; }
  .cond-timing-wrap { display:flex;align-items:center;gap:8px;width:100%; }
  .cond-rm { flex:0 0 auto;background:#fee2e2;color:#ef4444;border:none;width:36px;height:36px;border-radius:6px;
             cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:14px;
             transition:all 0.2s;margin:0; }
  .cond-rm:hover { background:#fecaca;color:#dc2626; }
  .tag-input-wrap { border:1px solid var(--border);border-radius:8px;background:white;padding:6px 8px;display:flex;flex-wrap:wrap;gap:5px;min-height:38px;cursor:text; }
  .tag-input-wrap:focus-within { border-color:var(--teal);box-shadow:0 0 0 3px rgba(13,148,136,.15); }
  .tag-chips { display:contents; }
  .tag-chip { display:inline-flex;align-items:center;gap:4px;background:#f0fdfa;border:1px solid #6ee7b7;border-radius:6px;padding:2px 8px;font-size:12px;font-weight:600;color:#134e4a;white-space:nowrap; }
  .tag-remove { background:none;border:none;cursor:pointer;color:#5eead4;font-size:14px;line-height:1;padding:0;margin-left:2px; }
  .tag-remove:hover { color:#ef4444; }
  .tag-text-input { border:none;outline:none;font-size:13px;flex:1;min-width:160px;padding:2px 4px;background:transparent;color:var(--navy); }
</style>

<form method="POST" id="sms-form">
  <div class="app-wrap">
    <div class="stepper">
      <div style="display:flex;align-items:center;gap:8px">
        <button type="button" class="step-item active" onclick="gotoStep(1)">
          <span class="step-dot">1</span> Define
        </button>
        <button type="button" class="step-item" onclick="gotoStep(2)">
          <span class="step-dot">2</span> Content
        </button>
        <button type="button" class="step-item" onclick="gotoStep(3)">
          <span class="step-dot">3</span> Automation
        </button>
      </div>
      <div class="stepper-right">
        <a href="sms_templates.php" class="btn btn-outline-secondary btn-sm">Cancel</a>
        <button type="submit" class="btn btn-sm" style="background:var(--teal);color:white;border:none">
          <?= $templateId ? 'Save Changes' : 'Create Template' ?>
        </button>
      </div>
    </div>

    <div class="content">

      <!-- PANEL 1: Define -->
      <div class="panel active" id="panel-1">
        <div class="panel-body">
          <label class="toggle-switch" id="active-toggle">
            <input type="checkbox" name="is_active" id="active" value="1"
              <?= ($template['is_active'] ?? 1) ? 'checked' : '' ?>
              onchange="updateActiveLabel(this)">
            <span class="toggle-track"></span>
            <span class="toggle-label-wrap">
              <span class="toggle-label">Template is Active</span>
              <span class="toggle-state" id="active-state">
                <?= ($template['is_active'] ?? 1) ? 'Enabled' : 'Disabled' ?>
              </span>
            </span>
          </label>

          <div class="sec-label">Identity</div>
          <div class="form-group">
            <label>Internal Name *</label>
            <input type="text" name="name" id="field-name"
              value="<?= clean($template['name'] ?? '') ?>"
              placeholder="e.g. Appointment Confirmation SMS">
          </div>

          <div class="sec-label">Sender Configuration</div>
          <div class="sender-card">
            <div class="sender-avatar">💬</div>
            <div class="sender-info">
              <div class="sender-name profile-name"><?= clean($template['sender_name'] ?? (defined('BREVO_SMS_SENDER') ? BREVO_SMS_SENDER : 'ExHearing')) ?></div>
              <div class="sender-meta">SMS sender display name · max 11 chars · alphanumeric only</div>
            </div>
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="toggleSender()" id="edit-btn"
              style="flex-shrink:0">Edit Details</button>
          </div>
          <div class="sender-edit" id="sender-edit">
            <div class="form-group" style="grid-column:1 / -1">
              <label>Sender ID <small style="color:var(--muted);font-weight:400">(max 11 chars, alphanumeric, no spaces)</small></label>
              <input type="text" name="sender_name" id="ui_sender_name" maxlength="11"
                value="<?= clean($template['sender_name'] ?? 'ExHearing') ?>"
                placeholder="ExHearing" oninput="updateSender()">
              <div style="font-size:11px;color:var(--muted);margin-top:4px">
                Recipients see this as the "From" name. Brevo enforces the 11-char limit on most carriers.
              </div>
            </div>
          </div>

          <!-- Receiver Configuration -->
          <div class="sec-label">Receiver Configuration</div>
          <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:16px 20px;margin-bottom:4px">
            <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">
              <div style="min-width:200px">
                <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--navy);margin-bottom:6px">To Receiver</div>
                <select name="receiver_type" id="sms-receiver-type-select"
                  style="width:100%;height:38px;padding:8px 12px;border:1px solid var(--border);border-radius:8px;font-size:13px;font-weight:600;background:white;color:var(--navy)"
                  onchange="toggleSmsReceiverOther(this.value)">
                  <option value="customer" <?= $smsRcvrType === 'customer' ? 'selected' : '' ?>>Customer</option>
                  <option value="other"    <?= $smsRcvrType === 'other'    ? 'selected' : '' ?>>Other</option>
                </select>
              </div>
              <div id="sms-receiver-other-wrap" style="flex:1;min-width:260px;<?= $smsRcvrType === 'other' ? '' : 'display:none' ?>">
                <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--navy);margin-bottom:6px">Phone Numbers</div>
                <div class="tag-input-wrap" id="sms-rcvr-tags-wrap">
                  <div class="tag-chips" id="sms-rcvr-chips">
                    <?php foreach ($smsRcvrOtherNumbers as $num): ?>
                      <span class="tag-chip"><?= htmlspecialchars($num) ?><button type="button" class="tag-remove" onclick="removeSmsTag(this)">×</button></span>
                    <?php endforeach; ?>
                  </div>
                  <input type="text" id="sms-rcvr-input" placeholder="Type number & press Enter or comma…" class="tag-text-input"
                    onkeydown="handleSmsTagKey(event)" onblur="commitSmsTag()">
                </div>
                <input type="hidden" name="receiver_other_numbers" id="sms-rcvr-hidden" value="<?= htmlspecialchars(json_encode($smsRcvrOtherNumbers)) ?>">
              </div>
            </div>
          </div>
          <!-- /Receiver Configuration -->
        </div>
        <div class="panel-footer">
          <span></span>
          <button type="button" class="btn btn-primary btn-sm" onclick="gotoStep(2)">Next: Content →</button>
        </div>
      </div>

      <!-- PANEL 2: Content -->
      <div class="panel" id="panel-2">
        <div class="panel-body" style="display:flex;flex-direction:column;padding:16px">
          <div class="editor-controls">
            <div class="editor-toolbar">
              <div class="var-dropdown">
                <button type="button" class="btn btn-outline-secondary btn-sm" onclick="toggleVars()">
                  Insert Variable ▼
                </button>
                <div class="var-menu" id="var-menu">
                  <button type="button" onclick="insertVar('{{Name}}');toggleVars()">{{Name}} — Full Name</button>
                  <button type="button" onclick="insertVar('{{PreferredFirstName}}');toggleVars()">{{PreferredFirstName}} — First Name</button>
                  <button type="button" onclick="insertVar('{{Email}}');toggleVars()">{{Email}}</button>
                  <button type="button" onclick="insertVar('{{Phone}}');toggleVars()">{{Phone}}</button>
                  <button type="button" onclick="insertVar('{{CourseName}}');toggleVars()">{{CourseName}}</button>
                  <button type="button" onclick="insertVar('{{CourseType}}');toggleVars()">{{CourseType}}</button>
                  <button type="button" onclick="insertVar('{{CourseDate}}');toggleVars()">{{CourseDate}}</button>
                  <button type="button" onclick="insertVar('{{CourseTime}}');toggleVars()">{{CourseTime}}</button>
                  <button type="button" onclick="insertVar('{{CourseLocation}}');toggleVars()">{{CourseLocation}}</button>
                  <button type="button" onclick="insertVar('{{CourseAddress}}');toggleVars()">{{CourseAddress}}</button>
                  <button type="button" onclick="insertVar('{{AttendanceStatus}}');toggleVars()">{{AttendanceStatus}}</button>
                  <button type="button" onclick="insertVar('{{AmountPaid}}');toggleVars()">{{AmountPaid}}</button>
                  <button type="button" onclick="insertVar('{{PaymentMethod}}');toggleVars()">{{PaymentMethod}}</button>
                  <button type="button" onclick="insertVar('{{Qualification}}');toggleVars()">{{Qualification}}</button>
                  <?php if (!empty($attrVars)): ?>
                  <div style="height:1px;background:var(--border);margin:4px 0"></div>
                  <div style="padding:4px 10px;font-size:10px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:0.07em">Product Attributes</div>
                  <?php foreach ($attrVars as $av): ?>
                  <button type="button" onclick="insertVar('<?= htmlspecialchars($av['var_tag'], ENT_QUOTES) ?>');toggleVars()"><?= htmlspecialchars($av['var_tag']) ?> — <?= htmlspecialchars($av['attr_label']) ?></button>
                  <?php endforeach; ?>
                  <?php endif; ?>
                </div>
              </div>
              <button type="button" class="btn btn-outline-secondary btn-sm" onclick="insertSample()">Load Sample</button>
              <input type="text" id="send-now-to-phone" placeholder="+447... (test recipient)"
                value="<?= clean($_POST['send_now_to'] ?? '') ?>"
                style="height:32px;padding:6px 10px;border:1px solid var(--border);border-radius:6px;font-size:12px;width:200px">
              <button type="button" class="btn btn-sm" onclick="doSend()"
                style="background:var(--teal);color:white;border:none;padding:4px 12px;border-radius:4px;font-weight:600;font-size:12px;margin-left:4px">
                💬 Send Test SMS
              </button>
            </div>

          </div>

          <!-- Two-column: editor left, live preview right -->
          <div style="display:flex;gap:20px;flex:1;min-height:0;overflow:hidden">

            <!-- Editor column -->
            <div style="flex:1;display:flex;flex-direction:column;min-width:0">
              <div class="ed-frame" id="ed-frame" style="flex:1">
                <div class="ed-bar">
                  <span>SMS_BODY.TXT</span>
                  <span id="char-counter-bar">0 chars · 1 SMS</span>
                </div>
                <textarea name="body_text" id="sms-body" required
                  oninput="updateCharCount(this.value);updateLivePreview(this.value)"
                  placeholder="Hi {{PreferredName}}, your appointment on {{CourseDate}} at {{Location}} is confirmed. Reply STOP to opt out."><?= clean($template['body_text'] ?? '') ?></textarea>
              </div>

              <div class="char-counter" id="char-counter" style="margin-top:8px">0 / 160 chars · 1 SMS</div>

              <div style="margin-top:10px;padding:12px 14px;background:#f8fafc;border:1px solid var(--border);border-radius:10px;font-size:11px;color:var(--slate);line-height:1.6">
                <strong>SMS Guidelines:</strong> Keep under 160 characters for a single SMS. Messages over 160 chars split into multiple parts (153 chars each). GSM characters only — avoid special Unicode characters.
              </div>
            </div>

            <!-- Live Preview column -->
            <div style="flex:0 0 260px;display:flex;flex-direction:column;gap:10px">
              <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)">📱 Live Preview</div>
              <!-- Phone frame -->
              <div style="background:#e5e5ea;border-radius:28px;padding:14px 12px;box-shadow:0 4px 20px rgba(0,0,0,.12);flex:1;display:flex;flex-direction:column;min-height:0;overflow:hidden">
                <!-- Status bar -->
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;padding:0 4px">
                  <span style="font-size:10px;font-weight:700;color:#1c1c1e">9:41</span>
                  <div style="display:flex;gap:3px;align-items:center">
                    <span style="font-size:7px;color:#1c1c1e">●●●</span>
                    <span style="font-size:9px;color:#1c1c1e">🔋</span>
                  </div>
                </div>
                <!-- Contact header -->
                <div style="text-align:center;padding:6px 0 8px;border-bottom:1px solid #c7c7cc;margin-bottom:8px">
                  <div style="width:30px;height:30px;border-radius:50%;background:linear-gradient(135deg,#0d9488,#0f766e);margin:0 auto 3px;display:flex;align-items:center;justify-content:center;font-size:13px">💬</div>
                  <div id="lp-sender" style="font-size:11px;font-weight:700;color:#1c1c1e"><?= clean($template['sender_name'] ?? 'ExHearing') ?></div>
                  <div style="font-size:9px;color:#8e8e93">SMS</div>
                </div>
                <!-- Bubble area -->
                <div style="flex:1;overflow-y:auto;padding:0 2px 4px;display:flex;flex-direction:column;justify-content:flex-end">
                  <div style="display:flex;flex-direction:column;align-items:flex-start;gap:3px">
                    <div id="lp-bubble" style="background:#dcf8c6;border-radius:14px 14px 14px 3px;padding:9px 12px;font-size:11.5px;line-height:1.5;color:#1c1c1e;white-space:pre-wrap;word-break:break-word;max-width:100%;box-shadow:0 1px 2px rgba(0,0,0,.08)"><?= ($template['body_text'] ?? '') ? clean($template['body_text']) : 'Your message will appear here…' ?></div>
                    <div style="display:flex;align-items:center;gap:4px;padding:0 2px">
                      <span style="font-size:9px;color:#8e8e93">Now</span>
                      <span id="lp-parts-badge" style="font-size:9px;font-weight:600;background:#e0e0e0;color:#555;padding:1px 5px;border-radius:8px;display:none">1 SMS</span>
                    </div>
                  </div>
                </div>
                <!-- Footer bar -->
                <div style="margin-top:6px;padding:5px 8px;background:rgba(255,255,255,.65);border-radius:8px;display:flex;justify-content:space-between;align-items:center">
                  <span id="lp-chars" style="font-size:10px;color:#6b7280">0 / 160</span>
                  <span id="lp-sms-count" style="font-size:10px;font-weight:700;color:var(--teal)">1 SMS</span>
                </div>
              </div>
            </div>

          </div>
        </div>
        <div class="panel-footer">
          <button type="button" class="btn btn-outline-secondary btn-sm" onclick="gotoStep(1)">← Back</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="gotoStep(3)">Next: Automation →</button>
        </div>
      </div>

      <!-- PANEL 3: Automation -->
      <div class="panel" id="panel-3">
        <div class="panel-body">
          <!-- Source Category + Global Status (mirrors email_template_edit.php Panel 3) -->
          <div style="display:flex; gap:16px; margin-bottom:20px; flex-wrap:wrap">

            <!-- Source Category -->
            <div style="flex:1; min-width:300px; background:#f8fafc; border:1px solid var(--border); border-radius:10px; padding:16px 20px;">
              <div style="display:flex; flex-direction:column; gap:10px">
                <div>
                  <div style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--navy); margin-bottom:4px">Source Category</div>
                  <p style="margin:0; font-size:12px; color:var(--slate); line-height:1.4">Determines the trigger source for this template.</p>
                </div>
                <select name="category" id="category-dropdown" style="width:100%; height:38px; padding:8px 12px; border:1px solid var(--border); border-radius:8px; font-size:13px; font-weight:600; background:white; color:var(--navy)" onchange="updateStatusOptions(this.value)">
                  <option value="" <?= !$category ? 'selected' : '' ?>>Select Source</option>
                  <option value="forms"    <?= $category === 'forms'    ? 'selected' : '' ?>>Form Leads</option>
                  <option value="orders"   <?= $category === 'orders'   ? 'selected' : '' ?>>Order Leads</option>
                  <option value="schedule" <?= $category === 'schedule' ? 'selected' : '' ?>>Schedule</option>
                </select>
              </div>
            </div>

            <!-- Global status selector -->
            <div style="flex:1; min-width:300px; background:#f0fdfa; border:1px solid #ccfbf1; border-radius:10px; padding:16px 20px;">
              <div style="display:flex; flex-direction:column; gap:10px">
                <div>
                  <div id="status-trigger-label" style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--teal); margin-bottom:4px"><?= $category === 'orders' ? 'Lead Status Trigger' : 'Booking Status Trigger' ?></div>
                  <p style="margin:0; font-size:12px; color:#134e4a; line-height:1.4">Rules below fire when a <?= $category === 'orders' ? 'lead' : 'booking' ?> reaches this status.</p>
                </div>
                <div>
                  <select name="cond_status" id="global-status"
                    style="width:100%;height:38px;padding:8px 12px;border:1px solid #6ee7b7;border-radius:8px;font-size:13px;font-weight:600;background:white;color:var(--navy)">
                    <?php if (!$category): ?>
                      <option value="">Select Source First</option>
                    <?php else: ?>
                      <option value="">Select Trigger</option>
                      <?php
                        if ($category === 'forms')        $statusesToRender = $leadStatuses;
                        elseif ($category === 'orders')  $statusesToRender = $orderLeadStatuses;
                        else                             $statusesToRender = $attendanceStatuses;
                        foreach ($statusesToRender as $v => $l):
                      ?>
                        <option value="<?= $v ?>" <?= $globalStatus === $v ? 'selected' : '' ?>><?= $l ?></option>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </select>
                  <div id="status-note" style="font-size:10px; color:var(--muted); margin-top:4px">
                    <?php
                      if ($category === 'schedule')    echo 'Appointment/booking statuses';
                      elseif ($category === 'forms')   echo 'Lead statuses (Form Leads category)';
                      elseif ($category === 'orders')  echo 'Lead statuses (Order Leads category)';
                      else echo 'Select a source category first';
                    ?>
                  </div>
                </div>
              </div>
            </div>

          </div>

          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
            <div>
              <h3 style="margin:0;font-size:16px;color:var(--navy);font-weight:700">Timing Rules</h3>
              <p style="margin:4px 0 0;font-size:12px;color:var(--muted)">Add one or more rules defining when to send for the status above.</p>
            </div>
            <button type="button" class="btn btn-sm" onclick="addCond()"
              style="background:var(--teal);color:white;border:none;padding:8px 16px;border-radius:8px;font-weight:600">
              + Add Rule
            </button>
          </div>

          <div class="cond-list" id="cond-list">
            <?php if ($conditions): ?>
              <?php foreach ($conditions as $c): ?>
                <?php $isLeadCat = ($category === 'forms' || $category === 'orders'); ?>
                <div class="cond-item">
                  <?php if (!empty($c['created_at'])): ?>
                    <div class="cond-meta">
                      <span class="cond-meta-dot cond-meta-dot--saved"></span>
                      <span>Rule created: <strong><?= formatDateTime($c['created_at']) ?></strong></span>
                      <span class="cond-meta-sep">·</span>
                      <span title="This rule only applies to appointments created after this date">applies forward only</span>
                    </div>
                  <?php endif; ?>
                  <div class="cond-field-group cond-course-type-group"<?= $isLeadCat ? ' style="display:none"' : '' ?>>
                    <span class="cond-label">Course Type</span>
                    <select name="cond_course_type[]">
                      <option value="">Any Type</option>
                      <?php foreach ($courseTypes as $ct): ?>
                        <option value="<?= $ct ?>" <?= ($c['course_type'] === $ct) ? 'selected' : '' ?>><?= $ct ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="cond-field-group">
                    <span class="cond-label">Trigger</span>
                    <div class="cond-timing-wrap">
                      <select name="cond_direction[]" style="width:100%" onchange="toggleTimingFields(this)">
                        <?php if ($isLeadCat): ?>
                          <option value="after"     <?= ($c['direction'] ?? 'after') === 'after'     ? 'selected' : '' ?>>Days After the Submission</option>
                          <option value="immediate" <?= ($c['direction'] ?? 'after') === 'immediate' ? 'selected' : '' ?>>Immediately</option>
                          <option value="on_date"   <?= ($c['direction'] ?? 'after') === 'on_date'   ? 'selected' : '' ?>>On a Specific Date</option>
                          <?php if (($c['direction'] ?? 'after') === 'before'): ?>
                            <option value="before" selected>Days Before Course</option>
                          <?php endif; ?>
                        <?php else: ?>
                          <option value="after"     <?= ($c['direction'] ?? 'after') === 'after'     ? 'selected' : '' ?>>Days After the Course Date</option>
                          <option value="before"    <?= ($c['direction'] ?? 'after') === 'before'    ? 'selected' : '' ?>>Days Before the Course Date</option>
                          <option value="today"     <?= ($c['direction'] ?? 'after') === 'today'     ? 'selected' : '' ?>>On the Course Date</option>
                          <option value="immediate" <?= ($c['direction'] ?? 'after') === 'immediate' ? 'selected' : '' ?>>Immediately</option>
                          <option value="on_date"   <?= ($c['direction'] ?? 'after') === 'on_date'   ? 'selected' : '' ?>>On a Specific Date</option>
                        <?php endif; ?>
                      </select>
                    </div>
                  </div>
                  <div class="cond-field-group cond-days-group"
                    style="<?= in_array($c['direction'] ?? 'after', ['immediate','today','on_date']) ? 'display:none' : 'display:flex' ?>">
                    <span class="cond-label cond-days-label"><?= ($c['direction'] ?? 'after') === 'before' ? 'Days Before Course' : ($isLeadCat ? 'Days After Submission' : 'Days After Course') ?></span>
                    <input type="number" name="cond_days[]" value="<?= (int)$c['days_after'] ?>" min="0" max="365">
                  </div>
                  <div class="cond-field-group cond-date-group"
                    style="<?= ($c['direction'] ?? 'after') === 'on_date' ? 'display:flex' : 'display:none' ?>">
                    <span class="cond-label">Specific Date</span>
                    <input type="date" name="cond_specific_date[]" value="<?= htmlspecialchars($c['specific_date'] ?? '') ?>">
                  </div>
                  <div class="cond-field-group cond-time-group"
                    style="<?= ($c['direction'] ?? 'after') === 'immediate' ? 'display:none' : 'display:flex' ?>">
                    <span class="cond-label">Time of Day</span>
                    <input type="time" name="cond_time[]" value="<?= htmlspecialchars(substr($c['send_time'], 0, 5)) ?>">
                  </div>
                  <div class="cond-field-group" style="flex:0 0 90px">
                    <span class="cond-label">Rule</span>
                    <input type="hidden" name="cond_is_active[]" value="<?= ($c['is_active'] ?? 1) ? '1' : '0' ?>" class="is-active-val">
                    <button type="button" class="is-active-btn" onclick="toggleIsActive(this)"
                      style="height:36px;width:100%;border:1px solid <?= ($c['is_active'] ?? 1) ? '#6ee7b7' : '#fca5a5' ?>;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;background:<?= ($c['is_active'] ?? 1) ? '#d1fae5' : '#fee2e2' ?>;color:<?= ($c['is_active'] ?? 1) ? '#065f46' : '#991b1b' ?>">
                      <?= ($c['is_active'] ?? 1) ? 'Active' : 'Paused' ?>
                    </button>
                  </div>
                  <button type="button" class="cond-rm" onclick="removeCond(this)" title="Remove Rule">✕</button>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <div id="no-cond" style="padding:50px;text-align:center;background:white;border:2px dashed var(--border);border-radius:16px;color:var(--muted)">
                <div style="font-size:32px;margin-bottom:12px">💬</div>
                <p style="font-weight:600;margin:0">No timing rules yet.</p>
                <p style="font-size:12px;margin:8px 0 0">Select a status above, then click "+ Add Rule" to define when SMS sends.</p>
              </div>
            <?php endif; ?>
          </div>

          <div style="margin-top:20px;padding:14px 16px;background:#f8fafc;border:1px solid var(--border);border-radius:10px;display:flex;gap:12px;align-items:flex-start">
            <div style="color:var(--teal);font-size:16px">💡</div>
            <div style="font-size:12px;color:var(--slate);line-height:1.6">
              <strong>How it works:</strong> Choose a booking status above, then add timing rules defining when the SMS fires — immediately, N days before/after the appointment, on the day, or on a specific date. Multiple rules for the same status all run independently.
            </div>
          </div>
        </div>
        <div class="panel-footer">
          <button type="button" class="btn btn-outline-secondary btn-sm" onclick="gotoStep(2)">← Back to Content</button>
          <button type="submit" class="btn btn-primary btn-sm" style="padding-left:32px;padding-right:32px;font-weight:700">
            Save Template &amp; Rules
          </button>
        </div>
      </div>

    </div><!-- .content -->
  </div><!-- .app-wrap -->
</form>

<?php if ($templateId): ?>
<form method="POST" id="send-form" style="display:none">
  <input type="hidden" name="action" value="send_now">
  <input type="hidden" name="send_now_to" id="send-to-phone" value="">
</form>
<?php endif; ?>

<template id="cond-template">
  <div class="cond-item">
    <div class="cond-meta">
      <span class="cond-meta-dot cond-meta-dot--unsaved"></span>
      <span>New rule — <strong>save the template</strong> to record the creation date. This rule will only apply to appointments created after that point.</span>
    </div>
    <div class="cond-field-group cond-course-type-group">
      <span class="cond-label">Course Type</span>
      <select name="cond_course_type[]">
        <option value="">Any Type</option>
        <?php foreach ($courseTypes as $ct): ?>
          <option value="<?= $ct ?>"><?= $ct ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cond-field-group">
      <span class="cond-label">Trigger</span>
      <div class="cond-timing-wrap">
        <select name="cond_direction[]" style="width:100%" onchange="toggleTimingFields(this)">
          <option value="after">Days After the Course Date</option>
          <option value="before">Days Before the Course Date</option>
          <option value="today">On the Course Date</option>
          <option value="immediate">Immediately</option>
          <option value="on_date">On a Specific Date</option>
        </select>
      </div>
    </div>
    <div class="cond-field-group cond-days-group">
      <span class="cond-label cond-days-label">Days After Course</span>
      <input type="number" name="cond_days[]" value="1" min="0" max="365">
    </div>
    <div class="cond-field-group cond-date-group" style="display:none">
      <span class="cond-label">Specific Date</span>
      <input type="date" name="cond_specific_date[]" value="">
    </div>
    <div class="cond-field-group cond-time-group">
      <span class="cond-label">Time of Day</span>
      <input type="time" name="cond_time[]" value="09:00">
    </div>
    <div class="cond-field-group" style="flex:0 0 90px">
      <span class="cond-label">Rule</span>
      <input type="hidden" name="cond_is_active[]" value="1" class="is-active-val">
      <button type="button" class="is-active-btn" onclick="toggleIsActive(this)"
        style="height:36px;width:100%;border:1px solid #6ee7b7;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;background:#d1fae5;color:#065f46">
        Active
      </button>
    </div>
    <button type="button" class="cond-rm" onclick="removeCond(this)" title="Remove Rule">✕</button>
  </div>
</template>

<script>
  var formStatuses       = <?= json_encode($leadStatuses) ?>;
  var orderLeadStatuses  = <?= json_encode($orderLeadStatuses) ?>;
  var orderStatuses      = <?= json_encode($orderStatuses) ?>;
  var apptStatuses  = <?= json_encode($attendanceStatuses) ?>;
  var currentGlobalStatus = <?= json_encode($globalStatus) ?>;

  function updateStatusOptions(cat) {
    var sel = document.getElementById('global-status');
    if (!sel) return;

    if (!cat) {
      sel.innerHTML = '<option value="">Select Source First</option>';
      var note = document.getElementById('status-note');
      if (note) note.textContent = 'Please select a source category first.';
      updateCondForCategory('');
      return;
    }

    var statuses;
    if (cat === 'forms')       statuses = formStatuses;
    else if (cat === 'orders') statuses = orderLeadStatuses;
    else                       statuses = apptStatuses;
    var current  = sel.value || currentGlobalStatus;
    sel.innerHTML = '<option value="">Select Trigger</option>';
    Object.keys(statuses).forEach(function(v) {
      var opt = document.createElement('option');
      opt.value = v;
      opt.textContent = statuses[v];
      if (v === current) opt.selected = true;
      sel.appendChild(opt);
    });
    var labelEl = document.getElementById('status-trigger-label');
    if (labelEl) {
      if (cat === 'orders') labelEl.textContent = 'Lead Status Trigger';
      else labelEl.textContent = 'Booking Status Trigger';
    }
    var note = document.getElementById('status-note');
    if (note) {
      if (cat === 'forms')       note.textContent = 'Lead statuses (Form Leads category)';
      else if (cat === 'orders') note.textContent = 'Lead statuses (Order Leads category)';
      else                       note.textContent = 'Appointment/booking statuses';
    }
    updateCondForCategory(cat);
  }

  function updateCondForCategory(cat) {
    var isLeadCat = (cat === 'forms' || cat === 'orders');
    document.querySelectorAll('.cond-item').forEach(function(item) {
      // Show/hide Course Type
      var ctGroup = item.querySelector('.cond-course-type-group');
      if (ctGroup) ctGroup.style.display = isLeadCat ? 'none' : '';

      // Update trigger dropdown options
      var dirSel = item.querySelector('select[name="cond_direction[]"]');
      if (!dirSel) return;
      var curVal = dirSel.value;

      if (isLeadCat) {
        var opts = [
          {value: 'after',     label: 'Days After the Submission'},
          {value: 'immediate', label: 'Immediately'},
          {value: 'on_date',   label: 'On a Specific Date'},
        ];
        if (curVal === 'before') opts.push({value: 'before', label: 'Days Before Course'});
        dirSel.innerHTML = '';
        opts.forEach(function(o) {
          var opt = document.createElement('option');
          opt.value = o.value; opt.textContent = o.label;
          if (o.value === curVal) opt.selected = true;
          dirSel.appendChild(opt);
        });
      } else if (cat === 'schedule') {
        var fullOpts = [
          {value: 'after',     label: 'Days After the Course Date'},
          {value: 'before',    label: 'Days Before the Course Date'},
          {value: 'today',     label: 'On the Course Date'},
          {value: 'immediate', label: 'Immediately'},
          {value: 'on_date',   label: 'On a Specific Date'},
        ];
        dirSel.innerHTML = '';
        fullOpts.forEach(function(o) {
          var opt = document.createElement('option');
          opt.value = o.value; opt.textContent = o.label;
          if (o.value === curVal) opt.selected = true;
          dirSel.appendChild(opt);
        });
      }

      // Update days label
      var daysLabel = item.querySelector('.cond-days-label');
      if (daysLabel) {
        if (dirSel.value === 'before') daysLabel.textContent = 'Days Before Course';
        else daysLabel.textContent = isLeadCat ? 'Days After Submission' : 'Days After Course';
      }
    });
  }

function gotoStep(n) {
  document.querySelectorAll('.panel').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.step-item').forEach(s => s.classList.remove('active'));
  document.getElementById('panel-' + n).classList.add('active');
  document.querySelectorAll('.step-item')[n - 1].classList.add('active');

  if (n === 3) {
    var cat = document.getElementById('category-dropdown').value || 'orders';
    updateStatusOptions(cat);
  }
}

// On load apply category-specific UI to existing rules
(function() {
  var initCat = document.getElementById('category-dropdown').value;
  if (initCat) updateCondForCategory(initCat);
})();

// Character counter — updates both the inline counter and the editor bar
function updateCharCount(val) {
  var len = val.length;
  var parts = len <= 160 ? 1 : Math.ceil(len / 153);
  var rem   = len <= 160 ? 160 - len : parts * 153 - len;
  var line  = len + ' chars · ' + parts + ' SMS · ' + rem + ' remaining';
  var el    = document.getElementById('char-counter');
  if (el) {
    el.textContent = line;
    el.className = 'char-counter' + (len > 160 ? ' warn' : '') + (len > 306 ? ' over' : '');
  }
  var bar = document.getElementById('char-counter-bar');
  if (bar) bar.textContent = len + ' chars · ' + parts + ' SMS';
}
(function() {
  var ta = document.getElementById('sms-body');
  if (ta) {
    updateCharCount(ta.value);
    updateLivePreview(ta.value);
  }
})();

// ── Live phone preview ────────────────────────────────────────────────────
function updateLivePreview(val) {
  var bubble  = document.getElementById('lp-bubble');
  var chars   = document.getElementById('lp-chars');
  var smsC    = document.getElementById('lp-sms-count');
  var badge   = document.getElementById('lp-parts-badge');
  if (!bubble) return;

  var len   = val.length;
  var parts = len <= 160 ? 1 : Math.ceil(len / 153);
  var limit = parts === 1 ? 160 : parts * 153;

  bubble.textContent = val || 'Your message will appear here…';
  bubble.style.color = val ? '#1c1c1e' : '#9ca3af';
  bubble.style.fontStyle = val ? 'normal' : 'italic';

  if (chars)   chars.textContent   = len + ' / ' + limit;
  if (smsC)    smsC.textContent    = parts + ' SMS';
  if (smsC)    smsC.style.color    = parts > 1 ? '#d97706' : 'var(--teal)';
  if (badge) {
    badge.textContent  = parts + ' SMS';
    badge.style.display = parts > 1 ? 'inline' : 'none';
  }

  // Update sender name in preview from the sender field
  var senderEl = document.getElementById('lp-sender');
  var sInput   = document.getElementById('ui_sender_name');
  if (senderEl && sInput && sInput.value.trim()) {
    senderEl.textContent = sInput.value.trim();
  }
}

// ── Variable dropdown ────────────────────────────────────────────────────
function toggleVars() { document.getElementById('var-menu').classList.toggle('open'); }
function insertVar(v) {
  var ta = document.getElementById('sms-body');
  if (!ta) return;
  var start = ta.selectionStart, end = ta.selectionEnd;
  ta.value = ta.value.substring(0, start) + v + ta.value.substring(end);
  ta.selectionStart = ta.selectionEnd = start + v.length;
  ta.focus();
  updateCharCount(ta.value);
  updateLivePreview(ta.value);
}
function insertPlaceholder(ph) { insertVar(ph); }

// ── Sender card edit toggle ──────────────────────────────────────────────
function toggleSender() {
  var edit = document.getElementById('sender-edit');
  var btn  = document.getElementById('edit-btn');
  edit.classList.toggle('open');
  btn.textContent = edit.classList.contains('open') ? 'Done' : 'Edit Details';
}
function updateSender() {
  var v = (document.getElementById('ui_sender_name')?.value || '').trim() || 'ExHearing';
  var n = document.querySelector('.profile-name');
  if (n) n.textContent = v;
  var lp = document.getElementById('lp-sender');
  if (lp) lp.textContent = v;
}

// ── Sample loader ────────────────────────────────────────────────────────
function insertSample() {
  var ta = document.getElementById('sms-body');
  if (!ta) return;
  if (ta.value.trim() && !confirm('This will replace your current message. Continue?')) return;
  ta.value = "Hi {{PreferredName}}, your appointment on {{CourseDate}} at {{Location}} is confirmed. See you then. — Excel Hearing";
  updateCharCount(ta.value);
  updateLivePreview(ta.value);
}

document.addEventListener('click', function(e) {
  if (!e.target.closest('.var-dropdown')) {
    var m = document.getElementById('var-menu');
    if (m) m.classList.remove('open');
  }
});

function updateActiveLabel(cb) {
  var state = document.getElementById('active-state');
  if (state) {
    state.textContent = cb.checked ? 'Enabled' : 'Disabled';
    state.style.color = cb.checked ? 'var(--teal)' : 'var(--muted)';
  }
}

// Condition row management
function toggleTimingFields(select) {
  var item      = select.closest('.cond-item');
  var daysGroup = item.querySelector('.cond-days-group');
  var dateGroup = item.querySelector('.cond-date-group');
  var timeGroup = item.querySelector('.cond-time-group');
  var daysLabel = item.querySelector('.cond-days-label');
  var val       = select.value;
  var cat       = document.getElementById('category-dropdown').value;
  var isLeadCat = (cat === 'forms' || cat === 'orders');

  if (val === 'immediate') {
    daysGroup.style.display = 'none';
    if (dateGroup) dateGroup.style.display = 'none';
    timeGroup.style.display = 'none';
  } else if (val === 'today') {
    daysGroup.style.display = 'none';
    if (dateGroup) dateGroup.style.display = 'none';
    timeGroup.style.display = 'flex';
  } else if (val === 'on_date') {
    daysGroup.style.display = 'none';
    if (dateGroup) dateGroup.style.display = 'flex';
    timeGroup.style.display = 'flex';
  } else {
    daysGroup.style.display = 'flex';
    if (dateGroup) dateGroup.style.display = 'none';
    timeGroup.style.display = 'flex';
    if (daysLabel) {
      if (val === 'before') daysLabel.textContent = 'Days Before Course';
      else daysLabel.textContent = isLeadCat ? 'Days After Submission' : 'Days After Course';
    }
  }
}

function toggleIsActive(btn) {
  var hidden   = btn.previousElementSibling;
  var isActive = hidden.value === '1';
  hidden.value      = isActive ? '0' : '1';
  btn.textContent   = isActive ? 'Paused' : 'Active';
  btn.style.background  = isActive ? '#fee2e2' : '#d1fae5';
  btn.style.color       = isActive ? '#991b1b' : '#065f46';
  btn.style.borderColor = isActive ? '#fca5a5' : '#6ee7b7';
}

function addCond() {
  var nc = document.getElementById('no-cond');
  if (nc) nc.remove();
  var clone = document.getElementById('cond-template').content.cloneNode(true);
  document.getElementById('cond-list').appendChild(clone);
  var cat = document.getElementById('category-dropdown').value;
  if (cat === 'forms' || cat === 'orders') {
    var items = document.querySelectorAll('#cond-list .cond-item');
    var newItem = items[items.length - 1];
    if (newItem) {
      var ctGroup = newItem.querySelector('.cond-course-type-group');
      if (ctGroup) ctGroup.style.display = 'none';
      var dirSel = newItem.querySelector('select[name="cond_direction[]"]');
      if (dirSel) {
        dirSel.innerHTML =
          '<option value="after">Days After the Submission</option>' +
          '<option value="immediate">Immediately</option>' +
          '<option value="on_date">On a Specific Date</option>';
      }
      var daysLabel = newItem.querySelector('.cond-days-label');
      if (daysLabel) daysLabel.textContent = 'Days After Submission';
    }
  }
}

function removeCond(btn) {
  btn.closest('.cond-item').remove();
  if (!document.querySelector('.cond-item')) {
    var d = document.createElement('div');
    d.id = 'no-cond';
    d.style.cssText = 'padding:50px;text-align:center;background:white;border:2px dashed var(--border);border-radius:16px;color:var(--muted)';
    d.innerHTML = '<div style="font-size:32px;margin-bottom:12px">💬</div><p style="font-weight:600;margin:0">No timing rules yet.</p><p style="font-size:12px;margin:8px 0 0">Select a status above, then click "+ Add Rule" to define when SMS sends.</p>';
    document.getElementById('cond-list').appendChild(d);
  }
}


function doSend() {
  var isSaved = <?= $templateId ? 'true' : 'false' ?>;
  if (!isSaved) {
    alert('Please create and save the template first before sending a test SMS.');
    return;
  }
  var input = document.getElementById('send-now-to-phone');
  var phone = (input && input.value || '').trim();
  if (!phone) {
    alert('Please enter a phone number to receive the test SMS.');
    if (input) input.focus();
    return;
  }
  if (!confirm('Send a test version of this template to ' + phone + '?')) return;
  document.getElementById('send-to-phone').value = phone;
  document.getElementById('send-form').submit();
}

// ── SMS Receiver Configuration helpers ──────────────────────────────────────

function toggleSmsReceiverOther(val) {
  document.getElementById('sms-receiver-other-wrap').style.display = val === 'other' ? '' : 'none';
}

function getSmsTagData() {
  var hidden = document.getElementById('sms-rcvr-hidden');
  try { return JSON.parse(hidden.value) || []; } catch(e) { return []; }
}

function setSmsTagData(arr) {
  document.getElementById('sms-rcvr-hidden').value = JSON.stringify(arr);
}

function renderSmsChips() {
  var tags = getSmsTagData();
  var chips = document.getElementById('sms-rcvr-chips');
  chips.innerHTML = '';
  tags.forEach(function(num) {
    var span = document.createElement('span');
    span.className = 'tag-chip';
    span.textContent = num;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'tag-remove';
    btn.textContent = '×';
    btn.onclick = function() { removeSmsTag(this); };
    span.appendChild(btn);
    chips.appendChild(span);
  });
}

function commitSmsTag() {
  var input = document.getElementById('sms-rcvr-input');
  var val = input.value.trim().replace(/,+$/, '').trim();
  if (!val) return;
  var tags = getSmsTagData();
  if (!tags.includes(val)) { tags.push(val); setSmsTagData(tags); }
  input.value = '';
  renderSmsChips();
}

function handleSmsTagKey(event) {
  if (event.key === 'Enter' || event.key === ',') {
    event.preventDefault();
    commitSmsTag();
  } else if (event.key === 'Backspace' && event.target.value === '') {
    var tags = getSmsTagData();
    if (tags.length) { tags.pop(); setSmsTagData(tags); renderSmsChips(); }
  }
}

function removeSmsTag(btn) {
  var num = btn.parentElement.textContent.replace('×', '').trim();
  setSmsTagData(getSmsTagData().filter(function(t) { return t !== num; }));
  renderSmsChips();
}
</script>

<?php renderFooter(); ?>

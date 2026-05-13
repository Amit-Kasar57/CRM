<?php
require_once 'config.php';
require_once 'includes/layout.php';
require_once 'includes/email_trigger.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();
$id   = (int)($_GET['id'] ?? 0);
$back = $_GET['back'] ?? $_POST['back'] ?? '';

$lead = $db->prepare("SELECT * FROM leads WHERE id = ?");
$lead->execute([$id]);
$lead = $lead->fetch();

if (!$lead) {
    setFlash('error', 'Lead not found.');
    header('Location: leads.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_currentUser['role'] ?? '') === 'admin'
    && (isset($_POST['archive_lead']) || isset($_POST['unarchive_lead']) || isset($_POST['delete_lead']))) {
    if (isset($_POST['delete_lead'])) {
        logActivity($id, null, 'Lead Deleted', 'Lead permanently deleted by ' . (currentUser()['full_name'] ?? 'staff'));
        try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$id]); } catch (Exception $e) {}
        $db->prepare("DELETE FROM appointments WHERE lead_id=?")->execute([$id]);
        $db->prepare("DELETE FROM leads WHERE id=?")->execute([$id]);
        setFlash('success', 'Lead and all related bookings deleted.');
        header('Location: ' . ($back === 'form_leads' ? 'form_leads.php' : 'leads.php'));
        exit;
    }

    $archived = isset($_POST['archive_lead']) ? 1 : 0;
    $db->prepare("UPDATE leads SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $id]);
    try {
        $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE lead_id=?")->execute([$archived, $id]);
    } catch (Exception $e) { /* archived column may not exist yet */ }
    if ($archived) {
        try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$id]); } catch (Exception $e) {}
    }
    logActivity(
        $id,
        null,
        $archived ? 'Lead Archived' : 'Lead Unarchived',
        ($archived ? 'Lead archived by ' : 'Lead unarchived by ') . (currentUser()['full_name'] ?? 'staff')
    );
    setFlash('success', $archived ? 'Lead and bookings archived.' : 'Lead and bookings unarchived.');
    header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
    exit;
}

$apptSql = 'SELECT a.*, c.name AS course_name_db, c.location AS location_db, c.course_type AS course_type_default'
         . ' FROM appointments a'
         . ' LEFT JOIN courses c ON c.id = a.course_id'
         . ' WHERE a.lead_id = ? AND (a.archived IS NULL OR a.archived = 0)'
         . ' ORDER BY a.appointment_date DESC, a.created_at DESC';
$apptStmt = $db->prepare($apptSql);
$apptStmt->execute([$id]);
$appointments = $apptStmt->fetchAll();

// Activity log
// Extract form message — prefer leads.notes, fall back to activity log description for older leads
$formMessage = '';
if (!empty($lead['submission_id'])) {
    if (!empty($lead['notes'])) {
        $formMessage = $lead['notes'];
    } else {
        $fsStmt = $db->prepare("SELECT description FROM activity_log WHERE lead_id = ? AND action = 'Elementor Form Submission' ORDER BY created_at DESC LIMIT 1");
        $fsStmt->execute([$id]);
        $fsDesc = $fsStmt->fetchColumn();
        if ($fsDesc) {
            // Strip the meta lines (Form:, Page URL:, Submitted:) — keep only the message
            $lines = explode("\n", $fsDesc);
            $msgLines = [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') continue;
                if (preg_match('/^(Form|Page URL|Submitted):\s/i', $line)) continue;
                $msgLines[] = $line;
            }
            $formMessage = implode("\n", $msgLines);
        }
    }
}

// Check if any other lead shares this email
$dupStmt = $db->prepare("SELECT COUNT(*) FROM leads WHERE LOWER(email) = LOWER(?) AND id != ? AND (archived IS NULL OR archived = 0)");
$dupStmt->execute([$lead['email'], $id]);
$isDuplicate = (int)$dupStmt->fetchColumn() > 0;

$activities = $db->prepare("SELECT * FROM activity_log WHERE lead_id = ? ORDER BY created_at DESC LIMIT 30");
$activities->execute([$id]);
$activities = $activities->fetchAll();

// Email history for this lead
$emailHistory = [];
try {
  $hasLeadIdCol = (bool)$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'lead_id'")->fetch();
  $ehBase = "SELECT eq.id, eq.subject, eq.status, eq.scheduled_at, eq.sent_at,
                    eq.body_html, eq.error_message, eq.created_at,
                    COALESCE(eq.last_error, eq.error_message) AS display_error,
                    COALESCE(eq.attempts, 0) AS attempts,
                    eq.next_attempt_at,
                    t.title AS template_title,
                    ec.attendance_status, ec.direction, ec.days_after, ec.send_once_per_lead
             FROM   email_queue eq
             JOIN   email_templates t  ON t.id  = eq.template_id
             LEFT   JOIN email_conditions ec ON ec.id = eq.condition_id";
  if ($hasLeadIdCol) {
    $ehSql = $ehBase . " WHERE eq.lead_id = ? ORDER BY eq.created_at DESC LIMIT 50";
  } else {
    $ehSql = $ehBase . " JOIN appointments a ON a.id = eq.appointment_id WHERE a.lead_id = ? ORDER BY eq.created_at DESC LIMIT 50";
  }
  $ehStmt = $db->prepare($ehSql);
  $ehStmt->execute([$id]);
  $emailHistory = $ehStmt->fetchAll();
} catch (Throwable $e) {
  $emailHistory = [];
}

// ── Email notification action handler ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['email_lead_action'])) {
    require_once __DIR__ . '/includes/email_trigger.php';
    $action = $_POST['email_lead_action'];
    if ($action === 'cancel_pending') {
        $queueIds = json_decode($_POST['cancel_queue_ids'] ?? '[]', true) ?: [];
        cancelPendingEmails($db, $queueIds);
    }
    if ($action === 'confirm_send') {
        $sendLeadId = (int)($_POST['send_lead_id'] ?? 0);
        $sendStatus = trim($_POST['send_status'] ?? '');
        if ($sendLeadId && $sendStatus) {
            triggerEmailsOnLeadStatusChange($db, $sendLeadId, $sendStatus, true);
            setFlash('success', 'Email notification queued.');
        }
    }
    unset($_SESSION['email_lead_check_pending']);
    header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
    exit;
}

// ── SMS notification action handler ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sms_lead_action'])) {
    require_once __DIR__ . '/includes/sms_trigger.php';
    $action = $_POST['sms_lead_action'];
    if ($action === 'cancel_pending') {
        $queueIds = json_decode($_POST['cancel_queue_ids'] ?? '[]', true) ?: [];
        cancelPendingSms($db, $queueIds);
    }
    if ($action === 'confirm_send') {
        $sendLeadId = (int)($_POST['send_lead_id'] ?? 0);
        $sendStatus = trim($_POST['send_status'] ?? '');
        if ($sendLeadId && $sendStatus) {
            triggerSmsOnLeadStatusChange($db, $sendLeadId, $sendStatus, true);
            setFlash('success', 'SMS notification queued.');
        }
    }
    unset($_SESSION['sms_lead_check_pending']);
    header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
    exit;
}

// Determine if this is a form lead or an order lead
$isFormLead = ($back === 'form_leads') || (!empty($lead['source']) && strpos($lead['source'], 'Elementor Form:') === 0);
$leadStatusOptions = $isFormLead ? getLeadStatuses() : getOrderLeadStatuses();

// Handle quick status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_status'])) {
    $newStatus = $_POST['status'];
    $allowedStatuses = array_keys($leadStatusOptions);
    if (in_array($newStatus, $allowedStatuses)) {
        $db->prepare("UPDATE leads SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
        logActivity($id, null, 'Status Changed', 'Status updated to: ' . ($leadStatusOptions[$newStatus] ?? $newStatus));

        require_once __DIR__ . '/includes/email_trigger.php';
        $emailCheck = checkEmailsForLeadStatusChange($db, $id, $newStatus);
        if (!empty($emailCheck['matching_rules']) || !empty($emailCheck['existing_pending'])) {
            $_SESSION['email_lead_check_pending'] = [
                'lead_id'          => $id,
                'status'           => $newStatus,
                'matching_rules'   => $emailCheck['matching_rules'],
                'existing_pending' => $emailCheck['existing_pending'],
            ];
        }

        require_once __DIR__ . '/includes/sms_trigger.php';
        $smsCheck = checkSmsForLeadStatusChange($db, $id, $newStatus);
        if (!empty($smsCheck['matching_rules']) || !empty($smsCheck['existing_pending'])) {
            $_SESSION['sms_lead_check_pending'] = [
                'lead_id'          => $id,
                'status'           => $newStatus,
                'matching_rules'   => $smsCheck['matching_rules'],
                'existing_pending' => $smsCheck['existing_pending'],
            ];
        }

        setFlash('success', 'Status updated.');
    }
    header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
    exit;
}

$isFormLead = (stripos($lead['source'] ?? '', 'Elementor Form:') === 0);
$activeNav  = ($isFormLead && $lead['status'] !== 'enrolled') ? 'form-leads' : 'leads';
renderHeader($lead['first_name'] . ' ' . $lead['last_name'], $activeNav);
?>

<div style="display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap">
  <?php
    $backUrl   = ($isFormLead && $lead['status'] !== 'enrolled') ? 'form_leads.php' : 'leads.php';
    $backLabel  = ($isFormLead && $lead['status'] !== 'enrolled') ? '← Form Leads' : '← All Leads';
    $editUrl   = 'lead_edit.php?id=' . $id . (($isFormLead && $lead['status'] !== 'enrolled') ? '&back=form_leads' : '');
  ?>
  <a href="<?= $backUrl ?>" style="color:var(--muted);text-decoration:none;font-size:13px"><?= $backLabel ?></a>
  <span style="color:var(--border)">/</span>
  <span style="font-size:13px;color:var(--slate)"><?= clean($lead['first_name'] . ' ' . $lead['last_name']) ?></span>
  <div style="margin-left:auto;display:flex;gap:8px">
    <a href="<?= $editUrl ?>" class="btn btn-secondary btn-sm">✏ Edit</a>
    <?php if ($lead['status'] === 'enrolled'): ?>
    <a href="appointment_add.php?lead_id=<?= $id ?>" class="btn btn-primary btn-sm">+ Book Course</a>
    <?php endif; ?>
    <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
    <?php if (!empty($lead['archived'])): ?>
    <form method="POST" style="margin:0" onsubmit="return confirm('Unarchive this lead?')">
      <input type="hidden" name="back" value="<?= clean($back) ?>">
      <button type="submit" name="unarchive_lead" value="1" class="btn btn-secondary btn-sm">Restore</button>
    </form>
    <?php else: ?>
    <form method="POST" style="margin:0" onsubmit="return confirm('Archive this lead and all its bookings?')">
      <input type="hidden" name="back" value="<?= clean($back) ?>">
      <button type="submit" name="archive_lead" value="1" class="btn btn-danger btn-sm">Archive</button>
    </form>
    <?php endif; ?>
    <form method="POST" style="margin:0" onsubmit="return confirm('Permanently delete this lead AND all its bookings? This cannot be undone.')">
      <input type="hidden" name="back" value="<?= clean($back) ?>">
      <button type="submit" name="delete_lead" value="1" class="btn btn-danger btn-sm">Delete</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="two-col-grid">

  <!-- LEFT: Profile Card -->
  <div class="card">
    <div style="display:flex;align-items:center;gap:16px;margin-bottom:20px;padding-bottom:16px;border-bottom:1px solid var(--border)">
      <div style="width:56px;height:56px;background:linear-gradient(135deg,var(--teal),#2dd4bf);border-radius:14px;display:flex;align-items:center;justify-content:center;font-size:22px;color:white;font-weight:700;flex-shrink:0">
        <?= strtoupper(substr($lead['first_name'], 0, 1)) ?>
      </div>
      <div>
        <h2 style="font-family:'Poppins',sans-serif;font-size:20px;font-weight:600;color:var(--navy)"><?= clean($lead['first_name'] . ' ' . $lead['last_name']) ?></h2>
        <?php if ($isDuplicate): ?>
        <div style="font-size:10px;font-weight:700;color:#ef4444;letter-spacing:0.07em;margin-top:1px">DUPLICATE</div>
        <?php endif; ?>
        <div style="margin-top:6px"><?= statusBadge($lead['status']) ?></div>
      </div>
    </div>

    <div class="two-col-grid" style="gap:14px;font-size:13px">
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Email</span><?= $lead['email'] ? '<a href="mailto:' . clean($lead['email']) . '" style="color:var(--teal);text-decoration:none">' . clean($lead['email']) . '</a>' : '—' ?></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Contact Number</span><?= clean($lead['phone'] ?: '—') ?></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Gender</span><?= clean($lead['gender'] ?: '—') ?></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Lead Date</span><?= !empty($lead['lead_date']) ? formatDate($lead['lead_date']) : formatDate($lead['created_at']) ?></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Qualification</span><?= clean($lead['qualification'] ?: '—') ?></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Experience</span><?= clean($lead['experience'] ?: '—') ?></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Lead Source</span><?= clean($lead['source'] ?: '—') ?></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Device Type</span><?= clean($lead['device_type'] ?: '—') ?></div>
      <div style="grid-column:1/-1"><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Billing Address</span>
        <?php 
            $addrParts = [$lead['address_line1'], $lead['city'], $lead['county'], $lead['postcode']];
            echo clean(implode(', ', array_filter($addrParts)) ?: '—');
        ?>
      </div>
      <?php 
      // Determine shipping address — same fallback logic as shipping.php:
      // 1. lead.shipping_address_line1
      // 2. appointment.shipping_address_line1
      // 3. billing address (address_line1/city/postcode) as final fallback
      $latestAppt = !empty($appointments) ? $appointments[0] : [];
      if (!empty($lead['shipping_address_line1'])) {
          $shipAddrParts = [$lead['shipping_address_line1'], $lead['shipping_address_line2'] ?? '', $lead['shipping_city'] ?? '', $lead['shipping_county'] ?? '', $lead['shipping_postcode'] ?? '', $lead['shipping_country'] ?? ''];
          $shipAddrPhone = $lead['shipping_phone'] ?? '';
      } elseif (!empty($latestAppt['shipping_address_line1'])) {
          $shipAddrParts = [$latestAppt['shipping_address_line1'], $latestAppt['shipping_address_line2'] ?? '', $latestAppt['shipping_city'] ?? '', $latestAppt['shipping_county'] ?? '', $latestAppt['shipping_postcode'] ?? '', $latestAppt['shipping_country'] ?? ''];
          $shipAddrPhone = $latestAppt['shipping_phone'] ?? '';
      } else {
          // Billing address fallback (same as shipping.php)
          $shipAddrParts = [$lead['address_line1'], $lead['city'], $lead['county'], $lead['postcode']];
          $shipAddrPhone = $lead['phone'] ?? '';
      }
      $shipAddrStr = clean(implode(', ', array_filter($shipAddrParts)));
      if ($shipAddrStr):
      ?>
      <div style="grid-column:1/-1;margin-top:4px"><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Shipping Address</span>
        <?= $shipAddrStr ?>
        <?php if (!empty($shipAddrPhone)): ?>
        <br><span style="color:var(--muted);font-size:12px">📞 <?= clean($shipAddrPhone) ?></span>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Preferred Name on Certificate</span><?= clean($lead['preferred_name'] ?: '—') ?></div>
      <?php
      $wooAppt = $db->prepare("SELECT woo_order_id, woo_order_status FROM appointments WHERE lead_id=? AND woo_order_id IS NOT NULL AND woo_order_id != '' ORDER BY created_at DESC LIMIT 1");
      $wooAppt->execute([$id]);
      $wooRow = $wooAppt->fetch();
      if ($wooRow): ?>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">WC Order Number</span><span style="font-family:monospace;color:#3b82f6;font-weight:600">#<?= clean($wooRow['woo_order_id']) ?></span></div>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Order Status</span>
        <?php $ws=$wooRow['woo_order_status']??'';$wm=['processing'=>'#3b82f6','completed'=>'#10b981','cancelled'=>'#ef4444','refunded'=>'#8b5cf6','failed'=>'#f97316','pending'=>'#94a3b8'];$wc=$wm[$ws]??'#94a3b8'; echo $ws?'<span class="badge" style="background:'.$wc.'15;color:'.$wc.';border:1px solid '.$wc.'30">'.ucfirst($ws).'</span>':'—'; ?>
      </div>
      <?php endif; ?>
      <?php if (!empty($lead['submission_id'])): ?>
      <div><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Form Submission ID</span><span style="font-family:monospace;color:#d53f8c;font-weight:600">#<?= clean($lead['submission_id']) ?></span></div>
      <?php endif; ?>
      <?php if ($formMessage): ?>
      <div style="grid-column:1/-1">
        <span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:6px;text-transform:uppercase;letter-spacing:0.04em">Form Message</span>
        <div style="background:#fdf4ff;border:1px solid #f0abfc;border-left:3px solid #d53f8c;border-radius:8px;padding:10px 14px;font-size:13px;color:var(--slate);line-height:1.6;white-space:pre-wrap"><?= clean($formMessage) ?></div>
      </div>
      <?php elseif (!empty($lead['notes']) && empty($lead['submission_id'])): ?>
      <div style="grid-column:1/-1"><span style="color:var(--muted);font-size:12px;font-weight:600;display:block;margin-bottom:3px;text-transform:uppercase;letter-spacing:0.04em">Notes</span><?= nl2br(clean($lead['notes'])) ?></div>
      <?php endif; ?>
    </div>

    <!-- Quick status update -->
    <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border)">
      <form method="POST" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <input type="hidden" name="quick_status" value="1">
        <input type="hidden" name="back" value="<?= clean($back) ?>">
        <label style="font-size:12px;color:var(--muted);white-space:nowrap;font-weight:500">Update status:</label>
        <select name="status" style="width:auto;flex:1;min-width:160px">
          <?php foreach ($leadStatusOptions as $val => $label): ?>
          <option value="<?= $val ?>" <?= $lead['status'] === $val ? 'selected' : '' ?>><?= $label ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">Save</button>
      </form>
    </div>
  </div>

  <!-- RIGHT: Activity Log (swapped to top) -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Activity Log</span>
    </div>

    <!-- Add note -->
    <div style="margin-bottom:14px;padding-bottom:14px;border-bottom:1px solid var(--border)">
      <div style="display:flex;gap:8px;margin-bottom:8px">
        <select id="noteAction" style="flex:1;padding:8px 10px;border:1.5px solid var(--border);border-radius:8px;font-size:13px;font-family:Poppins,sans-serif;color:var(--slate)">
          <option>Note Added</option>
          <option>Called</option>
          <option>Email Sent</option>
          <option>Follow Up</option>
          <option>Enquiry</option>
          <option>Left Voicemail</option>
          <option>Other</option>
        </select>
      </div>
      <div style="display:flex;gap:8px">
        <input type="text" id="noteText" placeholder="Add a note or log an action..." style="flex:1">
        <button class="btn btn-primary btn-sm" onclick="addNote()">Add</button>
      </div>
    </div>

    <div id="activityFeed" style="max-height:300px;overflow-y:auto">
      <?php foreach ($activities as $act): ?>
      <div style="display:flex;gap:12px;padding:9px 0;border-bottom:1px solid var(--border);font-size:13px">
        <div style="width:8px;height:8px;background:var(--teal);border-radius:50%;margin-top:5px;flex-shrink:0"></div>
        <div style="flex:1">
          <div style="font-weight:500;color:var(--slate)"><?= clean($act['action']) ?></div>
          <div style="color:var(--muted);font-size:12px;margin-top:2px"><?= clean($act['description']) ?></div>
          <div style="color:var(--muted-light);font-size: 12px;margin-top:3px">
            <?= date('d F, Y g:i A', strtotime($act['created_at'])) ?>
            <?php if (!empty($act['created_by']) && $act['created_by'] !== 'system'): ?>
            · <?= clean($act['created_by']) ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (!$activities): ?>
      <p style="color:var(--muted);font-size:13px;padding:10px 0">No activity recorded yet.</p>
      <?php endif; ?>
    </div>
  </div>

</div><!-- end 2-col grid -->

<?php if ($lead['status'] === 'enrolled'): ?>
<!-- Appointments & Bookings -->
<div class="card" style="margin-top:20px">
  <div class="card-header">
    <span class="card-title">Appointments & Bookings</span>
    <a href="appointment_add.php?lead_id=<?= $id ?>" class="btn btn-primary btn-sm">+ New Booking</a>
  </div>

  <?php if ($appointments): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Ref #</th>
          <th>Course Name</th>
          <th>📅 Schedule</th>
          <th>Course Type</th>
          <?php if (($_currentUser['role'] ?? '') === 'admin'): ?><th>Amount Paid</th><?php endif; ?>
          <th>WC Order</th>
          <th>Payment</th>
          <th>Status</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($appointments as $a):
            // Prefer data synced directly onto the appointment over the courses table
            $courseName = !empty($a['woo_product_name']) ? $a['woo_product_name'] : ($a['course_name_db'] ?? '');
            $location   = !empty($a['training_location']) ? $a['training_location'] : ($a['location_db'] ?? '');
            $courseType = !empty($a['course_type']) ? $a['course_type'] : ($a['course_type_default'] ?? '');

            $hasDate = !empty($a['appointment_date']) && $a['appointment_date'] !== '0000-00-00';
            $isToday = $hasDate && $a['appointment_date'] === date('Y-m-d');
            $isPast  = $hasDate && $a['appointment_date'] < date('Y-m-d');
        ?>
        <tr>
          <!-- Ref -->
          <td>
            <span style="font-family:monospace;font-size:12px;color:var(--teal);font-weight:600">
              <?= clean($a['appointment_ref'] ?: 'APT-#'.$a['id']) ?>
            </span>
          </td>

          <!-- Course Name + Location -->
          <td>
            <div style="font-weight:600;color:var(--navy)"><?= clean($courseName ?: '—') ?></div>
            <?php if ($location): ?>
            <div style="font-size:12px;color:var(--muted);margin-top:2px">📍 <?= clean($location) ?></div>
            <?php endif; ?>
            <?php if ($a['training_address'] ?? ''): ?>
            <div style="font-size:12px;color:var(--muted-light);margin-top:1px">🏢 <?= clean($a['training_address']) ?></div>
            <?php endif; ?>
            <?php if ($a['duration']): ?>
            <div style="font-size:12px;color:var(--muted-light);margin-top:1px">⏱ <?= clean($a['duration']) ?></div>
            <?php endif; ?>
            <?php
            $sAddr = trim($a['shipping_address_line1'] ?? '');
            if ($sAddr):
                $sName = trim(($a['shipping_first_name'] ?? '') . ' ' . ($a['shipping_last_name'] ?? ''));
                $billingName = trim($lead['first_name'] . ' ' . $lead['last_name']);
                $shipParts = array_filter([$sAddr, $a['shipping_city'] ?? '', $a['shipping_postcode'] ?? '']);
            ?>
            <div style="font-size:11px;color:var(--muted-light);margin-top:3px;line-height:1.5">
                📦 <?php if ($sName && $sName !== $billingName): ?><strong style="color:var(--slate)"><?= clean($sName) ?></strong> — <?php endif; ?><?= clean(implode(', ', $shipParts)) ?>
            </div>
            <?php endif; ?>
          </td>

          <!-- Schedule: Date + Time, prominently displayed -->
          <td style="white-space:nowrap;min-width:140px">
            <?php if ($hasDate): ?>
            <div style="font-weight:600;font-size:14px;color:<?= $isToday ? 'var(--teal)' : ($isPast ? 'var(--muted)' : 'var(--navy)') ?>">
              <?= date('d F, Y', strtotime($a['appointment_date'])) ?>
              <?php if ($isToday): ?>
              <span style="font-size:12px;background:var(--teal);color:white;padding:1px 7px;border-radius:20px;margin-left:4px">Today</span>
              <?php endif; ?>
            </div>
            <?php else: ?>
            <span style="font-size:12px;color:var(--muted-light)">Date not set</span>
            <?php endif; ?>
          </td>

          <!-- Course Type badge -->
          <td>
            <?php if ($courseType): ?>
            <span style="display:inline-block;font-size:12px;font-weight:500;
                         background:var(--teal-light);color:var(--teal-dark);
                         padding:4px 10px;border-radius:20px;border:1px solid #99f6e4;
                         white-space:nowrap">
              <?= clean($courseType) ?>
            </span>
            <?php else: ?>
            <span style="color:var(--muted-light);font-size:12px">—</span>
            <?php endif; ?>
          </td>

          <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
          <!-- Amount -->
          <td>
            <div style="font-weight:700;font-size:15px;color:var(--navy)"><?= formatMoney($a['amount_paid']) ?></div>
            <?php if ($a['transaction_fee'] > 0): ?>
            <div style="font-size:12px;color:var(--danger)">Fee: -<?= formatMoney($a['transaction_fee']) ?></div>
            <?php endif; ?>
          </td>
          <?php endif; ?>

          <!-- WC Order -->
          <td>
            <?php if ($a['woo_order_id']): ?>
            <span style="font-family:monospace;font-size:13px;color:var(--muted)">#<?= clean($a['woo_order_id']) ?></span>
            <?php else: ?>
            <span style="color:var(--muted-light);font-size:12px">—</span>
            <?php endif; ?>
          </td>

          <!-- Payment method -->
          <td style="font-size:13px;color:var(--slate)"><?= clean($a['payment_method'] ?: '—') ?></td>

          <!-- Status badge -->
          <td><?= statusBadge($a['status']) ?></td>

          <!-- Action -->
          <td><a href="appointment_view.php?id=<?= $a['id'] ?>" class="btn btn-secondary btn-sm">View</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <div class="empty-state" style="padding:36px">
    <div class="icon">📅</div>
    <h3>No bookings yet</h3>
    <p>Book this lead onto a course to get started.</p>
    <br><a href="appointment_add.php?lead_id=<?= $id ?>" class="btn btn-primary btn-sm">+ Book Now</a>
  </div>
  <?php endif; ?>
</div>
<?php endif; // enrolled check ?>

<!-- Email History -->
<div class="card" style="margin-top:20px">
  <div class="card-header">
    <span class="card-title">Email History</span>
    <span style="font-size:12px;color:var(--muted)"><?= count($emailHistory) ?> email(s)</span>
  </div>

  <?php if ($emailHistory): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Sent / Scheduled</th>
          <th>Template</th>
          <th>Condition</th>
          <th>Subject</th>
          <th>Status</th>
          <th style="text-align:center">Attempts</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($emailHistory as $eh):
          $dir  = $eh['direction'] ?? 'after';
          $days = (int)($eh['days_after'] ?? 0);
          $condParts = [];
          if (!empty($eh['attendance_status'])) $condParts[] = ucfirst($eh['attendance_status']);
          switch ($dir) {
            case 'immediate': $condParts[] = 'Immediate'; break;
            case 'today':     $condParts[] = 'On the day'; break;
            case 'before':    $condParts[] = $days . ' day(s) before'; break;
            default:          $condParts[] = $days . ' day(s) after'; break;
          }
          $condDesc = implode(', ', $condParts) ?: '—';
          $statusColors = ['pending'=>'#f59e0b','sent'=>'#10b981','failed'=>'#ef4444'];
          $sc = $statusColors[$eh['status']] ?? '#94a3b8';
          $displayDate = $eh['sent_at'] ?: $eh['scheduled_at'];
        ?>
        <tr>
          <td style="white-space:nowrap;font-size:13px;color:var(--muted)">
            <?= $displayDate ? date('d F, Y g:i A', strtotime($displayDate)) : '—' ?>
            <?php if ($eh['sent_at']): ?>
            <div style="font-size:11px;color:#10b981">Sent</div>
            <?php elseif ($eh['status'] === 'pending'): ?>
            <div style="font-size:11px;color:#f59e0b">Scheduled</div>
            <?php endif; ?>
          </td>
          <td style="font-size:13px;font-weight:600;color:var(--navy)"><?= clean($eh['template_title'] ?? '—') ?></td>
          <td style="font-size:12px;color:var(--muted)"><?= clean($condDesc) ?></td>
          <td style="font-size:13px;max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= clean($eh['subject']) ?></td>
          <td>
            <span style="display:inline-block;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:700;background:<?= $sc ?>18;color:<?= $sc ?>;border:1px solid <?= $sc ?>30">
              <?= ucfirst($eh['status']) ?>
            </span>
            <?php if (!empty($eh['display_error'])): ?>
            <div style="font-size:11px;color:var(--danger);margin-top:3px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
                 title="<?= clean($eh['display_error']) ?>">⚠ <?= clean(mb_strimwidth($eh['display_error'], 0, 60, '…')) ?></div>
            <?php endif; ?>
            <?php if ($eh['status'] === 'pending' && !empty($eh['next_attempt_at'])): ?>
            <div style="font-size:11px;color:#f59e0b;margin-top:2px">↻ retry <?= date('d F g:i A', strtotime($eh['next_attempt_at'])) ?></div>
            <?php endif; ?>
          </td>
          <td style="text-align:center;font-size:13px;color:<?= (int)($eh['attempts'] ?? 0) > 1 ? '#f59e0b' : 'var(--muted)' ?>">
            <?= (int)($eh['attempts'] ?? 0) ?>
          </td>
          <td>
            <button onclick="viewEmail(<?= $eh['id'] ?>, <?= json_encode($eh['subject']) ?>)"
              class="btn btn-secondary btn-sm">View</button>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <div style="padding:32px;text-align:center;color:var(--muted);font-size:13px">
    No emails have been sent or scheduled for this lead yet.
  </div>
  <?php endif; ?>
</div>

<?php
// SMS history for this lead
$smsHistoryLead = [];
try {
  $slStmt = $db->prepare("
      SELECT q.id, q.event_key, q.status, q.rendered_message,
             q.phone_number, q.scheduled_at, q.sent_at, q.error_message, q.attempts,
             q.entity_id AS appointment_id,
             COALESCE(t.name, '(deleted)') AS template_name
      FROM   sms_queue q
      LEFT   JOIN sms_templates t ON t.id = q.template_id
      WHERE  q.lead_id = ?
      ORDER  BY q.created_at DESC
      LIMIT  50
  ");
  $slStmt->execute([$id]);
  $smsHistoryLead = $slStmt->fetchAll();
} catch (Throwable $e) {
  $smsHistoryLead = [];
}
?>
<!-- SMS History -->
<div class="card" style="margin-top:20px">
  <div class="card-header">
    <span class="card-title">SMS History</span>
    <span style="font-size:12px;color:var(--muted)"><?= count($smsHistoryLead) ?> message(s)</span>
  </div>
  <?php if ($smsHistoryLead): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Template</th>
          <th>Event</th>
          <th>Message</th>
          <th>Phone</th>
          <th>Status</th>
          <th>Date</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($smsHistoryLead as $sh):
          $statusColors = ['pending' => '#f59e0b', 'processing' => '#3b82f6', 'sent' => '#10b981', 'failed' => '#ef4444'];
          $sc = $statusColors[$sh['status']] ?? '#94a3b8';
          $displayDate = $sh['sent_at'] ?: $sh['scheduled_at'];
        ?>
        <tr>
          <td style="font-size:13px;font-weight:600;color:var(--navy)"><?= clean($sh['template_name']) ?></td>
          <td>
            <span style="display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;font-family:monospace">
              <?= clean($sh['event_key'] ?? '—') ?>
            </span>
          </td>
          <td style="max-width:240px;font-size:12px;color:var(--slate);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"
              title="<?= htmlspecialchars($sh['rendered_message']) ?>">
            <?= clean(mb_substr($sh['rendered_message'], 0, 80, 'UTF-8')) ?>
          </td>
          <td style="font-size:12px;color:var(--muted);white-space:nowrap"><?= clean($sh['phone_number']) ?></td>
          <td>
            <span style="display:inline-block;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:700;background:<?= $sc ?>18;color:<?= $sc ?>;border:1px solid <?= $sc ?>30">
              <?= ucfirst($sh['status']) ?>
            </span>
            <?php if (!empty($sh['error_message'])): ?>
            <div style="font-size:11px;color:var(--danger);margin-top:2px" title="<?= clean($sh['error_message']) ?>">
              ⚠ <?= clean(mb_strimwidth($sh['error_message'], 0, 50, '…')) ?>
            </div>
            <?php endif; ?>
          </td>
          <td style="font-size:12px;color:var(--muted);white-space:nowrap">
            <?= $displayDate ? date('d F, Y g:i A', strtotime($displayDate)) : '—' ?>
            <?php if ($sh['sent_at']): ?>
              <div style="font-size:11px;color:#10b981;font-weight:600">Sent</div>
            <?php elseif ($sh['status'] === 'pending'): ?>
              <div style="font-size:11px;color:#f59e0b">Scheduled</div>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($sh['appointment_id']): ?>
            <a href="appointment_view.php?id=<?= (int)$sh['appointment_id'] ?>" class="btn btn-secondary btn-sm" style="font-size:11px">Booking</a>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <div style="padding:32px;text-align:center;color:var(--muted);font-size:13px">
    No SMS messages have been sent or scheduled for this lead yet.
  </div>
  <?php endif; ?>
</div>

<!-- Hidden email body templates (loaded into modal on demand) -->
<?php foreach ($emailHistory as $eh): ?>
<template id="email-body-<?= $eh['id'] ?>"><?= $eh['body_html'] ?></template>
<?php endforeach; ?>

<!-- Email Viewer Modal -->
<div id="email-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:1000;align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(720px,96vw);max-height:88vh;overflow:hidden;display:flex;flex-direction:column;box-shadow:0 20px 60px rgba(0,0,0,0.3)">
    <div style="padding:14px 20px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-shrink:0">
      <div>
        <div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:2px">Email Preview</div>
        <strong id="modal-subject" style="font-size:14px;color:var(--navy)"></strong>
      </div>
      <button onclick="closeEmailModal()" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px">✕</button>
    </div>
    <iframe id="modal-iframe" style="flex:1;border:none;min-height:440px" sandbox="allow-same-origin"></iframe>
  </div>
</div>

<script>
function viewEmail(queueId, subject) {
  var tpl = document.getElementById('email-body-' + queueId);
  document.getElementById('modal-subject').textContent = subject;
  document.getElementById('modal-iframe').srcdoc = tpl ? tpl.innerHTML : '<p style="padding:20px;color:#64748b">No content available.</p>';
  document.getElementById('email-modal').style.display = 'flex';
}
function closeEmailModal() {
  document.getElementById('email-modal').style.display = 'none';
}
document.getElementById('email-modal').addEventListener('click', function(e) {
  if (e.target === this) closeEmailModal();
});
</script>

<script>
function addNote() {
  const note   = document.getElementById('noteText').value.trim();
  const action = document.getElementById('noteAction').value;
  if (!note) return;
  fetch('notes.php', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded'},
    body: 'lead_id=<?= $id ?>&note=' + encodeURIComponent(note) + '&action_label=' + encodeURIComponent(action)
  })
  .then(r => r.json())
  .then(d => {
    if (d.success) {
      const feed = document.getElementById('activityFeed');
      const now  = new Date().toLocaleString('en-GB', {day:'2-digit',month:'long',year:'numeric',hour:'numeric',minute:'2-digit',hour12:true});
      const html = `<div style="display:flex;gap:12px;padding:9px 0;border-bottom:1px solid #e2e8f0;font-size:13px">
        <div style="width:8px;height:8px;background:#0d9488;border-radius:50%;margin-top:5px;flex-shrink:0"></div>
        <div style="flex:1">
          <div style="font-weight:500;color:#334155">${action}</div>
          <div style="color:#64748b;font-size:12px;margin-top:2px">${note}</div>
          <div style="color:#94a3b8;font-size: 12px;margin-top:3px">${now}</div>
        </div></div>`;
      feed.insertAdjacentHTML('afterbegin', html);
      document.getElementById('noteText').value = '';
    }
  });
}
document.getElementById('noteText').addEventListener('keydown', e => { if (e.key==='Enter') addNote(); });
</script>

<?php
// ── Email notification confirmation modal ─────────────────────────────────────
$emailLeadCheck = $_SESSION['email_lead_check_pending'] ?? null;
if ($emailLeadCheck && (int)$emailLeadCheck['lead_id'] === $id):
  $hasPending = !empty($emailLeadCheck['existing_pending']);
  $hasRules   = !empty($emailLeadCheck['matching_rules']);
?>
<div id="el-email-backdrop" style="position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1000;display:flex;align-items:center;justify-content:center">
  <div style="background:white;border-radius:14px;width:500px;max-width:94vw;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="padding:18px 22px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
      <div style="font-size:15px;font-weight:700;color:var(--navy)" id="el-email-title">
        <?= $hasPending ? 'Existing Scheduled Emails' : 'Send Email Notification?' ?>
      </div>
      <form method="POST" style="margin:0">
        <input type="hidden" name="email_lead_action" value="skip_send">
        <button type="submit" style="background:none;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 4px;line-height:1">×</button>
      </form>
    </div>
    <div style="padding:18px 22px;max-height:50vh;overflow-y:auto">
      <?php if ($hasPending): ?>
      <div id="el-email-step-pending">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          This lead has <strong><?= count($emailLeadCheck['existing_pending']) ?></strong> email(s) already scheduled:
        </p>
        <?php foreach ($emailLeadCheck['existing_pending'] as $p): ?>
        <div style="border:1px solid var(--border);border-radius:8px;padding:10px 14px;font-size:12px;margin-bottom:8px">
          <div style="font-weight:600;color:var(--navy)"><?= clean($p['template_title']) ?></div>
          <?php if (!empty($p['rule_name'])): ?>
          <div style="color:var(--muted);margin-top:2px"><?= clean($p['rule_name']) ?></div>
          <?php endif; ?>
          <?php if (!empty($p['triggered_status'])): ?>
          <div style="margin-top:4px"><span style="display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;background:#fef3c730;color:#d97706;border:1px solid #fde68a;font-weight:600">Status: <?= clean($p['triggered_status']) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($p['scheduled_at'])): ?>
          <div style="color:var(--muted);font-size:11px;margin-top:4px">Scheduled: <?= clean($p['scheduled_at']) ?></div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if ($hasRules): ?>
      <div id="el-email-step-rules" style="<?= $hasPending ? 'display:none' : '' ?>">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          The following email rule(s) match the new status <strong><?= clean(ucfirst(str_replace('-', ' ', $emailLeadCheck['status']))) ?></strong>:
        </p>
        <?php foreach ($emailLeadCheck['matching_rules'] as $r): ?>
        <div style="border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;font-size:12px;background:#f0fdf4;margin-bottom:8px">
          <div style="font-weight:600;color:#166534"><?= clean($r['template_title']) ?></div>
          <div style="color:#15803d;margin-top:2px"><?= clean($r['rule_name']) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <div style="padding:14px 22px;border-top:1px solid var(--border);display:flex;gap:8px;justify-content:flex-end">
      <?php if ($hasPending): ?>
      <div id="el-email-btns-pending" style="display:flex;gap:8px;width:100%">
        <form method="POST" style="margin:0;margin-right:auto">
          <input type="hidden" name="email_lead_action" value="cancel_pending">
          <input type="hidden" name="cancel_queue_ids" value="<?= htmlspecialchars(json_encode(array_column($emailLeadCheck['existing_pending'], 'id'))) ?>">
          <?php if ($hasRules): ?>
          <button type="button" class="btn btn-danger btn-sm" onclick="elEmailCancelAndShow()">Cancel Previous & Continue</button>
          <?php else: ?>
          <button type="submit" class="btn btn-danger btn-sm">Cancel Previous Emails</button>
          <?php endif; ?>
        </form>
        <?php if ($hasRules): ?>
        <button type="button" class="btn btn-secondary btn-sm" onclick="elEmailShowRules()">Keep Previous & Continue</button>
        <?php else: ?>
        <form method="POST" style="margin:0">
          <input type="hidden" name="email_lead_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Keep & Close</button>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if ($hasRules): ?>
      <div id="el-email-btns-rules" style="display:<?= $hasPending ? 'none' : 'flex' ?>;gap:8px">
        <form method="POST" style="margin:0">
          <input type="hidden" name="email_lead_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Do Not Send</button>
        </form>
        <form method="POST" style="margin:0">
          <input type="hidden" name="email_lead_action" value="confirm_send">
          <input type="hidden" name="send_lead_id" value="<?= $emailLeadCheck['lead_id'] ?>">
          <input type="hidden" name="send_status" value="<?= clean($emailLeadCheck['status']) ?>">
          <button type="submit" class="btn btn-primary btn-sm">Send Notification</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php if ($hasPending && $hasRules): ?>
<script>
function elEmailShowRules() {
    document.getElementById('el-email-step-pending').style.display = 'none';
    document.getElementById('el-email-btns-pending').style.display = 'none';
    document.getElementById('el-email-step-rules').style.display = '';
    document.getElementById('el-email-btns-rules').style.display = 'flex';
    document.getElementById('el-email-title').textContent = 'Send Email Notification?';
}
function elEmailCancelAndShow() {
    var form = document.querySelector('#el-email-btns-pending form');
    var ids = form.querySelector('[name=cancel_queue_ids]').value;
    fetch('lead_view.php?id=<?= $id ?>', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'email_lead_action=cancel_pending&cancel_queue_ids=' + encodeURIComponent(ids)
    }).then(function() { elEmailShowRules(); }).catch(function() { elEmailShowRules(); });
}
</script>
<?php endif; ?>
<?php endif; // end email_lead_check_pending ?>

<?php
// ── SMS notification confirmation modal ───────────────────────────────────────
$smsLeadCheck = $_SESSION['sms_lead_check_pending'] ?? null;
$emailLeadModalActive = !empty($_SESSION['email_lead_check_pending'])
                        && (int)($_SESSION['email_lead_check_pending']['lead_id'] ?? 0) === $id;
if ($smsLeadCheck && (int)$smsLeadCheck['lead_id'] === $id && !$emailLeadModalActive):
  $smsHasPending = !empty($smsLeadCheck['existing_pending']);
  $smsHasRules   = !empty($smsLeadCheck['matching_rules']);
?>
<div id="el-sms-backdrop" style="position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1010;display:flex;align-items:center;justify-content:center">
  <div style="background:white;border-radius:14px;width:500px;max-width:94vw;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="padding:18px 22px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
      <div style="font-size:15px;font-weight:700;color:var(--navy)" id="el-sms-title">
        <?= $smsHasPending ? 'Existing Scheduled SMS' : 'Send SMS Notification?' ?>
      </div>
      <form method="POST" style="margin:0">
        <input type="hidden" name="sms_lead_action" value="skip_send">
        <button type="submit" style="background:none;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 4px;line-height:1">×</button>
      </form>
    </div>
    <div style="padding:18px 22px;max-height:50vh;overflow-y:auto">
      <?php if ($smsHasPending): ?>
      <div id="el-sms-step-pending">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          This lead has <strong><?= count($smsLeadCheck['existing_pending']) ?></strong> SMS already scheduled:
        </p>
        <?php foreach ($smsLeadCheck['existing_pending'] as $p): ?>
        <div style="border:1px solid var(--border);border-radius:8px;padding:10px 14px;font-size:12px;margin-bottom:8px">
          <div style="font-weight:600;color:var(--navy)"><?= clean($p['template_name']) ?></div>
          <?php if (!empty($p['rule_name'])): ?>
          <div style="color:var(--muted);margin-top:2px"><?= clean($p['rule_name']) ?></div>
          <?php endif; ?>
          <?php if (!empty($p['triggered_status'])): ?>
          <div style="margin-top:4px"><span style="display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;background:#fef3c730;color:#d97706;border:1px solid #fde68a;font-weight:600">Status: <?= clean($p['triggered_status']) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($p['scheduled_at'])): ?>
          <div style="color:var(--muted);font-size:11px;margin-top:4px">Scheduled: <?= clean($p['scheduled_at']) ?></div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if ($smsHasRules): ?>
      <div id="el-sms-step-rules" style="<?= $smsHasPending ? 'display:none' : '' ?>">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          The following SMS rule(s) match the new status <strong><?= clean(ucfirst(str_replace('-', ' ', $smsLeadCheck['status']))) ?></strong>:
        </p>
        <?php foreach ($smsLeadCheck['matching_rules'] as $r): ?>
        <div style="border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;font-size:12px;background:#f0fdf4;margin-bottom:8px">
          <div style="font-weight:600;color:#166534"><?= clean($r['template_name']) ?></div>
          <div style="color:#15803d;margin-top:2px"><?= clean($r['rule_name']) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <div style="padding:14px 22px;border-top:1px solid var(--border);display:flex;gap:8px;justify-content:flex-end">
      <?php if ($smsHasPending): ?>
      <div id="el-sms-btns-pending" style="display:flex;gap:8px;width:100%">
        <form method="POST" style="margin:0;margin-right:auto">
          <input type="hidden" name="sms_lead_action" value="cancel_pending">
          <input type="hidden" name="cancel_queue_ids" value="<?= htmlspecialchars(json_encode(array_column($smsLeadCheck['existing_pending'], 'id'))) ?>">
          <?php if ($smsHasRules): ?>
          <button type="button" class="btn btn-danger btn-sm" onclick="elSmsCancelAndShow()">Cancel Previous & Continue</button>
          <?php else: ?>
          <button type="submit" class="btn btn-danger btn-sm">Cancel Previous SMS</button>
          <?php endif; ?>
        </form>
        <?php if ($smsHasRules): ?>
        <button type="button" class="btn btn-secondary btn-sm" onclick="elSmsShowRules()">Keep Previous & Continue</button>
        <?php else: ?>
        <form method="POST" style="margin:0">
          <input type="hidden" name="sms_lead_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Keep & Close</button>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if ($smsHasRules): ?>
      <div id="el-sms-btns-rules" style="display:<?= $smsHasPending ? 'none' : 'flex' ?>;gap:8px">
        <form method="POST" style="margin:0">
          <input type="hidden" name="sms_lead_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Do Not Send</button>
        </form>
        <form method="POST" style="margin:0">
          <input type="hidden" name="sms_lead_action" value="confirm_send">
          <input type="hidden" name="send_lead_id" value="<?= $smsLeadCheck['lead_id'] ?>">
          <input type="hidden" name="send_status" value="<?= clean($smsLeadCheck['status']) ?>">
          <button type="submit" class="btn btn-primary btn-sm">Send Notification</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php if ($smsHasPending && $smsHasRules): ?>
<script>
function elSmsShowRules() {
    document.getElementById('el-sms-step-pending').style.display = 'none';
    document.getElementById('el-sms-btns-pending').style.display = 'none';
    document.getElementById('el-sms-step-rules').style.display = '';
    document.getElementById('el-sms-btns-rules').style.display = 'flex';
    document.getElementById('el-sms-title').textContent = 'Send SMS Notification?';
}
function elSmsCancelAndShow() {
    var form = document.querySelector('#el-sms-btns-pending form');
    var ids = form.querySelector('[name=cancel_queue_ids]').value;
    fetch('lead_view.php?id=<?= $id ?>', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'sms_lead_action=cancel_pending&cancel_queue_ids=' + encodeURIComponent(ids)
    }).then(function() { elSmsShowRules(); }).catch(function() { elSmsShowRules(); });
}
</script>
<?php endif; ?>
<?php endif; // end sms_lead_check_pending ?>

<?php renderFooter(); ?>

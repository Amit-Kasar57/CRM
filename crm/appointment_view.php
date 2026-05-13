<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();
$id = (int) ($_GET['id'] ?? 0);

// Safe column-check for preferred_name — page won't break if column missing
$hasPreferredName = false;
try {
  $hasPreferredName = $db->query("SHOW COLUMNS FROM leads LIKE 'preferred_name'")->rowCount() > 0;
} catch (Exception $e) {
}
$prefNameSelect = $hasPreferredName ? ', l.preferred_name' : '';

$stmt = $db->prepare("
    SELECT a.*, CONCAT(l.first_name,' ',l.last_name) AS student_name, l.first_name, l.last_name, l.email, l.phone,
           l.qualification, l.experience, l.gender, l.address_line1, l.city, l.postcode{$prefNameSelect},
           l.shipping_address_line1  AS lead_ship_addr1,
           l.shipping_address_line2  AS lead_ship_addr2,
           l.shipping_city           AS lead_ship_city,
           l.shipping_county         AS lead_ship_county,
           l.shipping_postcode       AS lead_ship_postcode,
           l.shipping_country        AS lead_ship_country,
           l.shipping_phone          AS lead_ship_phone,
           c.name AS course_name, c.location, c.course_type, c.duration AS course_duration,
           l.id AS lead_id,
           a.shipping_first_name, a.shipping_last_name,
           a.shipping_address_line1 AS appt_ship_addr1, a.shipping_address_line2 AS appt_ship_addr2, 
           a.shipping_city AS appt_ship_city, a.shipping_county AS appt_ship_county, 
           a.shipping_postcode AS appt_ship_postcode, a.shipping_country AS appt_ship_country,
           a.shipping_phone AS appt_ship_phone
    FROM appointments a
    JOIN leads l ON l.id = a.lead_id
    JOIN courses c ON c.id = a.course_id
    WHERE a.id = ?
");
$stmt->execute([$id]);
$appt = $stmt->fetch();

if (!$appt) {
  setFlash('error', 'Appointment not found.');
  header('Location: appointments.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
  && ($_currentUser['role'] ?? '') === 'admin'
  && (isset($_POST['archive_appointment']) || isset($_POST['unarchive_appointment']) || isset($_POST['delete_appointment']))) {
  if (isset($_POST['delete_appointment'])) {
    logActivity($appt['lead_id'], $id, 'Booking Deleted', 'Booking permanently deleted from appointment detail');
    $db->prepare("DELETE FROM appointments WHERE id=?")->execute([$id]);
    setFlash('success', 'Booking deleted.');
    header('Location: appointments.php');
    exit;
  }

  $archived = isset($_POST['archive_appointment']) ? 1 : 0;
  $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $id]);
  logActivity(
    $appt['lead_id'],
    $id,
    $archived ? 'Booking Archived' : 'Booking Unarchived',
    $archived ? 'Booking archived from appointment detail' : 'Booking restored from appointment detail'
  );
  setFlash('success', $archived ? 'Booking archived.' : 'Booking unarchived.');
  header("Location: appointment_view.php?id=$id");
  exit;
}

// Activity log entries for THIS appointment (Update Log under Student Details).
// Filtered by appointment_id so it only shows changes/events for this booking,
// not the lead's wider activity history.
$apptActivity = [];
try {
  $alStmt = $db->prepare("
        SELECT action, description, created_by, created_at
        FROM   activity_log
        WHERE  appointment_id = ?
        ORDER  BY created_at DESC
        LIMIT  30
    ");
  $alStmt->execute([$id]);
  $apptActivity = $alStmt->fetchAll();
} catch (Throwable $e) {
  // activity_log missing or schema older — fail soft, just hide the section
  $apptActivity = [];
}

// ── SMS notification action handlers ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sms_action'])) {
  require_once __DIR__ . '/includes/sms_trigger.php';
  $action = $_POST['sms_action'];

  // Cancel old pending SMS
  if ($action === 'cancel_pending') {
    $queueIds = json_decode($_POST['cancel_queue_ids'] ?? '[]', true) ?: [];
    cancelPendingSms($db, $queueIds);
  }

  // Confirm sending new notification
  if ($action === 'confirm_send') {
    $sendApptId = (int)($_POST['send_appt_id'] ?? 0);
    $sendStatus = trim($_POST['send_status'] ?? '');
    if ($sendApptId && $sendStatus) {
      triggerSmsOnStatusChange($db, $sendApptId, $sendStatus, true);
      setFlash('success', 'SMS notification queued.');
    }
  }

  // Skip — just dismiss
  if ($action === 'skip_send') {
    // do nothing
  }

  unset($_SESSION['sms_check_pending']);
  header("Location: appointment_view.php?id=$id");
  exit;
}

// ── Email notification action handlers ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['email_action'])) {
  require_once __DIR__ . '/includes/email_trigger.php';
  $action = $_POST['email_action'];

  // Cancel old pending emails
  if ($action === 'cancel_pending') {
    $queueIds = json_decode($_POST['cancel_queue_ids'] ?? '[]', true) ?: [];
    cancelPendingEmails($db, $queueIds);
  }

  // Confirm sending new notification
  if ($action === 'confirm_send') {
    $sendApptId = (int)($_POST['send_appt_id'] ?? 0);
    $sendStatus = trim($_POST['send_status'] ?? '');
    if ($sendApptId && $sendStatus) {
      triggerEmailsOnStatusChange($db, $sendApptId, $sendStatus, true);
      setFlash('success', 'Email notification queued.');
    }
  }

  // Skip — just dismiss
  if ($action === 'skip_send') {
    // do nothing
  }

  unset($_SESSION['email_check_pending']);
  header("Location: appointment_view.php?id=$id");
  exit;
}

// Schedule & Status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_schedule'])) {
  $newStatus = $_POST['status'] ?? $appt['status'];
  $newDate = $_POST['appointment_date'] ?? $appt['appointment_date'];
  $newTime = $_POST['appointment_time'] ?? $appt['appointment_time'];
  $newLocation = trim($_POST['training_location'] ?? '');
  $newAddress = trim($_POST['training_address'] ?? '');
  $newProductName = trim($_POST['product_name'] ?? '');

  // Only overwrite woo_product_name if a product was explicitly chosen
  $saveProductName = $newProductName ?: $appt['woo_product_name'];

  $db->prepare("UPDATE appointments SET status=?, appointment_date=?, appointment_time=?,
                  training_location=?, training_address=?, woo_product_name=?, updated_at=NOW() WHERE id=?")
    ->execute([$newStatus, $newDate, $newTime, $newLocation, $newAddress, $saveProductName, $id]);

  $leadNewStatus = null;
  if (in_array($newStatus, ['attended', 'completed'])) {
    $db->prepare("UPDATE leads SET status='completed' WHERE id=?")->execute([$appt['lead_id']]);
    $leadNewStatus = 'completed';
  } elseif ($newStatus === 'cancelled' || $newStatus === 'refunded') {
    $db->prepare("UPDATE leads SET status=? WHERE id=?")->execute([$newStatus, $appt['lead_id']]);
    $leadNewStatus = $newStatus;
  }

  $statusChanged = ($newStatus !== $appt['status']);
  if ($statusChanged) {
    // Record when the status last changed (used by cron forward-only scoping)
    try { $db->prepare("UPDATE appointments SET status_changed_at=NOW() WHERE id=?")->execute([$id]); } catch (Throwable $e) {}

    // Fire forms-category automation when appointment status cascades to lead status
    if ($leadNewStatus !== null) {
      require_once __DIR__ . '/includes/email_trigger.php';
      triggerEmailsOnLeadStatusChange($db, $appt['lead_id'], $leadNewStatus);
      require_once __DIR__ . '/includes/sms_trigger.php';
      triggerSmsOnLeadStatusChange($db, $appt['lead_id'], $leadNewStatus);
    }
  }

  // Check for matching email rules — DON'T queue automatically
  if ($statusChanged) {
    require_once __DIR__ . '/includes/email_trigger.php';
    $checkResult = checkEmailsForStatusChange($db, $id, $newStatus);
    if (!empty($checkResult['matching_rules']) || !empty($checkResult['existing_pending'])) {
      $_SESSION['email_check_pending'] = [
        'appt_id'          => $id,
        'status'           => $newStatus,
        'matching_rules'   => $checkResult['matching_rules'],
        'existing_pending' => $checkResult['existing_pending'],
      ];
    }
  }

  // Check for matching SMS rules — DON'T queue automatically (email-parity)
  if ($statusChanged) {
    require_once __DIR__ . '/includes/sms_trigger.php';
    $smsCheckResult = checkSmsForStatusChange($db, $id, $newStatus);
    if (!empty($smsCheckResult['matching_rules']) || !empty($smsCheckResult['existing_pending'])) {
      $_SESSION['sms_check_pending'] = [
        'appt_id'          => $id,
        'status'           => $newStatus,
        'matching_rules'   => $smsCheckResult['matching_rules'],
        'existing_pending' => $smsCheckResult['existing_pending'],
      ];
    }
  }

  $logParts = ["Status: $newStatus", "Date: " . formatDate($newDate)];
  if ($newTime)
    $logParts[] = "Time: $newTime";
  if ($newProductName)
    $logParts[] = "Product: $newProductName";
  if ($newLocation)
    $logParts[] = "Location: $newLocation";
  logActivity($appt['lead_id'], $id, 'Schedule Updated', implode(', ', $logParts));

  setFlash('success', 'Schedule updated.' . ($statusChanged ? ' Please review email notification options.' : ''));
  header("Location: appointment_view.php?id=$id");
  exit;
}

// Load product master list for the Schedule Options dropdown
$wooProductsList = [];
try {
  $db->exec("CREATE TABLE IF NOT EXISTS woo_products (
        id INT AUTO_INCREMENT PRIMARY KEY, woo_product_id INT NOT NULL,
        name VARCHAR(255) NOT NULL DEFAULT '', location VARCHAR(255) NOT NULL DEFAULT '',
        address TEXT NOT NULL DEFAULT '', course_type VARCHAR(100) NOT NULL DEFAULT '',
        duration VARCHAR(50) NOT NULL DEFAULT '', synced_at DATETIME DEFAULT NULL,
        UNIQUE KEY idx_woo_product_id (woo_product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $wooProductsList = $db->query("SELECT name, location, address FROM woo_products ORDER BY name ASC")->fetchAll();
} catch (Exception $e) {
  // Table may not exist yet — no products to show
}

renderHeader('Appointment Detail', 'appointments');

// Check for resend confirmation pending
$resendPending = $_SESSION['email_resend_pending'] ?? null;
if ($resendPending && (int)($resendPending['appt_id'] ?? 0) !== $id) {
  $resendPending = null; // belongs to a different appointment
}
?>

<?php if ($resendPending): ?>
<div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:10px;padding:16px 18px;margin-bottom:16px">
  <div style="font-weight:600;color:#92400e;margin-bottom:6px">Email already sent — resend?</div>
  <p style="font-size:13px;color:#78350f;margin:0 0 10px">
    A notification was already sent for the
    <strong><?= htmlspecialchars(ucfirst(str_replace('-',' ',$resendPending['status']))) ?></strong> status.
    The following rule(s) were skipped:
  </p>
  <ul style="margin:0 0 12px;padding-left:18px;font-size:13px;color:#78350f">
    <?php foreach ($resendPending['dupes'] as $d): ?>
      <li><?= htmlspecialchars($d['rule_name']) ?></li>
    <?php endforeach; ?>
  </ul>
  <div style="display:flex;gap:8px">
    <form method="POST" style="margin:0">
      <input type="hidden" name="confirm_email_resend" value="1">
      <input type="hidden" name="resend_appt_id" value="<?= (int)$resendPending['appt_id'] ?>">
      <input type="hidden" name="resend_status" value="<?= htmlspecialchars($resendPending['status']) ?>">
      <button type="submit" class="btn btn-primary btn-sm">Yes, Resend Notification</button>
    </form>
    <form method="POST" style="margin:0">
      <input type="hidden" name="skip_email_resend" value="1">
      <button type="submit" class="btn btn-secondary btn-sm">Skip</button>
    </form>
  </div>
</div>
<?php endif; ?>

<div style="display:flex;align-items:center;gap:12px;margin-bottom:20px">
  <a href="appointments.php" style="color:var(--muted);text-decoration:none;font-size:13px">← Appointments</a>
  <span style="color:var(--border)">/</span>
  <span style="font-size:13px;color:var(--slate)"><?= clean($appt['appointment_ref'] ?: '#' . $id) ?></span>
  <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
    <span style="margin-left:auto;display:flex;gap:8px">
      <?php if (!empty($appt['archived'])): ?>
        <form method="POST" style="margin:0" onsubmit="return confirm('Unarchive this booking?')">
          <button type="submit" name="unarchive_appointment" value="1" class="btn btn-secondary btn-sm">Restore</button>
        </form>
      <?php else: ?>
        <form method="POST" style="margin:0" onsubmit="return confirm('Archive this booking?')">
          <button type="submit" name="archive_appointment" value="1" class="btn btn-secondary btn-sm">Archive</button>
        </form>
      <?php endif; ?>
      <form method="POST" style="margin:0" onsubmit="return confirm('Permanently delete this booking? This cannot be undone.')">
        <button type="submit" name="delete_appointment" value="1" class="btn btn-danger btn-sm">Delete</button>
      </form>
    </span>
  <?php endif; ?>
</div>

<div class="two-col-grid">

  <!-- Appointment Info -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Booking Details</span>
      <?= statusBadge($appt['status']) ?>
    </div>

    <div style="display:grid;gap:14px;font-size: 14px">
      <div class="two-col-grid" style="gap:10px">
        <div><span style="color:var(--muted);font-size: 12px;display:block">REF</span><strong
            style="font-family:monospace"><?= clean($appt['appointment_ref'] ?: '—') ?></strong></div>
        <div><span style="color:var(--muted);font-size: 12px;display:block">WOOCOMMERCE
            ORDER</span><?= clean($appt['woo_order_id'] ? '#' . $appt['woo_order_id'] : '—') ?></div>
        <div>
          <span style="color:var(--muted);font-size: 12px;display:block">COURSE / PRODUCT</span>
          <?php
          // Show WooCommerce product name if stored (the actual booking product),
          // otherwise fall back to the CRM course name
          $display_course = !empty($appt['woo_product_name']) ? $appt['woo_product_name'] : $appt['course_name'];
          echo clean($display_course);
          ?>
        </div>
        <div>
          <span style="color:var(--muted);font-size: 12px;display:block">LOCATION</span>
          <?php
          // Show training_location from product attribute if set, otherwise fall back to course location
          $display_location = !empty($appt['training_location']) ? $appt['training_location'] : $appt['location'];
          echo clean($display_location ?: '—');
          ?>
        </div>
        <?php if (!empty($appt['training_address'])): ?>
          <div style="grid-column:1/-1">
            <span style="color:var(--muted);font-size: 12px;display:block">TRAINING ADDRESS</span>
            <?= nl2br(clean($appt['training_address'])) ?>
          </div>
        <?php endif; ?>
        <div><span style="color:var(--muted);font-size: 12px;display:block">COURSE
            TYPE</span><?= clean($appt['course_type']) ?></div>
        <div>
          <span style="color:var(--muted);font-size: 12px;display:block">DATE</span>
          <strong><?= formatDate($appt['appointment_date']) ?></strong>
        </div>
        <div><span
            style="color:var(--muted);font-size: 12px;display:block">DURATION</span><?= clean($appt['duration']) ?>
        </div>
        <?php if ($hasPreferredName && !empty($appt['preferred_name'])): ?>
          <div style="grid-column:1/-1"><span style="color:var(--muted);font-size: 12px;display:block">PREFERRED NAME ON
              CERTIFICATE</span><?= clean($appt['preferred_name']) ?></div>
        <?php endif; ?>
      </div>

      <hr style="border:none;border-top:1px solid var(--border)">

      <?php
      // Parse fee details from WooCommerce order note (woo_fee_details column).
      // Falls back to calculated estimates when no synced note is available.
      $grossAmount = (float) $appt['amount_paid'];
      $feeItems = [];
      $rawFeeNote = trim($appt['woo_fee_details'] ?? '');
      if ($rawFeeNote !== '') {
        // Format: "Fee details:\n\nLabel: Value\n\nLabel: Value\n..."
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n|\<br\s*\/?\>/i', $rawFeeNote))));
        $found = false;
        foreach ($lines as $line) {
          if (!$found) {
            if (stripos($line, 'Fee details') !== false) {
              $found = true;
            }
            continue;
          }
          $sep = strpos($line, ': ');
          if ($sep !== false) {
            $feeItems[] = [
              'label' => substr($line, 0, $sep),
              'value' => substr($line, $sep + 2),
            ];
          }
        }
      }
      // Fallback calculated values used only when no synced fee note exists
      if (empty($feeItems)) {
        $baseFee = round($grossAmount * 0.015 + 0.25, 2);
        $vatFee = round($baseFee * 0.20, 2);
        $netPayout = round($grossAmount - $baseFee - $vatFee, 2);
        $feeItems = [
          ['label' => 'Base fee (1.5% + £0.25)', 'value' => '-' . formatMoney($baseFee), 'estimated' => true],
          ['label' => 'Tax UK VAT (20%)', 'value' => '-' . formatMoney($vatFee), 'estimated' => true],
          ['label' => 'Net Payout', 'value' => formatMoney($netPayout) . ' GBP', 'estimated' => true],
        ];
      }
      ?>
      <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
        <div style="display:flex;align-items:baseline;gap:10px;margin-bottom:12px">
          <div>
            <span style="color:var(--muted);font-size:12px;display:block">AMOUNT PAID</span>
            <strong style="font-size:22px;color:var(--navy)"><?= formatMoney($grossAmount) ?></strong>
          </div>
        </div>
      <?php endif; ?>

      <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
        <!-- Fee breakdown (sourced from WooCommerce order note) -->
        <div style="background:var(--bg);border:1px solid var(--border);border-radius:10px;padding:14px">
          <div
            style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:var(--muted);margin-bottom:10px">
            Fee Details
            <?php if (!empty($feeItems[0]['estimated'])): ?>
              <span style="font-weight:400;font-size:10px;color:var(--muted);margin-left:6px">(estimated — no order note
                synced)</span>
            <?php endif; ?>
          </div>
          <?php
          $lastIdx = count($feeItems) - 1;
          foreach ($feeItems as $fi => $feeItem):
            $isLast = ($fi === $lastIdx);
            $isNegative = (strpos($feeItem['value'], '-') === 0);
            $valueColor = $isLast ? 'var(--success)' : ($isNegative ? 'var(--danger)' : 'var(--navy)');
            $rowStyle = $isLast
              ? 'display:flex;justify-content:space-between;font-size:14px;padding:8px 0 2px;font-weight:700'
              : 'display:flex;justify-content:space-between;font-size:13px;padding:5px 0;border-bottom:1px solid var(--border)';
            ?>
            <div style="<?= $rowStyle ?>">
              <span style="color:var(--slate)"><?= clean($feeItem['label']) ?></span>
              <span
                style="color:<?= $valueColor ?>;font-weight:<?= $isLast ? '700' : '500' ?>"><?= clean($feeItem['value']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="two-col-grid" style="gap:10px">
        <div><span style="color:var(--muted);font-size: 12px;display:block">PAYMENT
            METHOD</span><?= clean($appt['payment_method'] ?: '—') ?></div>
        <div><span style="color:var(--muted);font-size: 12px;display:block">PAYMENT
            DATE</span><?= formatDate($appt['payment_date']) ?></div>
        <?php if ($appt['payment_ref']): ?>
          <div style="grid-column:1/-1"><span style="color:var(--muted);font-size: 12px;display:block">PAYMENT
              REF</span><code
              style="font-size:12px;background:var(--bg);padding:2px 6px;border-radius:4px"><?= clean($appt['payment_ref']) ?></code>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($appt['notes']): ?>
        <div><span
            style="color:var(--muted);font-size: 12px;display:block;margin-bottom:4px">NOTES</span><?= nl2br(clean($appt['notes'])) ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Schedule Options (Editable Date/Time/Location/Status) -->
    <div style="margin-top:20px;padding:16px;background:var(--bg);border-radius:10px;border:1px solid var(--border)">
      <form method="POST">
        <input type="hidden" name="update_schedule" value="1">
        <div
          style="font-size:12px;font-weight:700;color:var(--muted);text-transform:uppercase;margin-bottom:12px;letter-spacing:0.03em">
          Schedule Options
        </div>

        <!-- Date + Time -->
        <div class="two-col-grid" style="gap:10px;margin-bottom:10px">
          <div>
            <label style="display:block;font-size:11px;color:var(--muted);margin-bottom:4px">Date</label>
            <input type="date" name="appointment_date" value="<?= $appt['appointment_date'] ?>"
              style="width:100%;font-size:13px">
          </div>
          <div>
            <label style="display:block;font-size:11px;color:var(--muted);margin-bottom:4px">Time</label>
            <input type="time" name="appointment_time" value="<?= $appt['appointment_time'] ?>"
              style="width:100%;font-size:13px">
          </div>
        </div>

        <?php if ($wooProductsList): ?>
          <!-- Product from master list -->
          <div style="margin-bottom:10px">
            <label style="display:block;font-size:11px;color:var(--muted);margin-bottom:4px">
              Course / Product
              <a href="woo_products.php"
                style="font-size:10px;color:var(--teal);margin-left:6px;text-decoration:none">Manage list →</a>
            </label>
            <select name="product_name" id="sched-product" style="width:100%;font-size:13px">
              <option value="">— Keep current (<?= clean($appt['woo_product_name'] ?: 'not set') ?>) —</option>
              <?php foreach ($wooProductsList as $wp): ?>
                <option value="<?= clean($wp['name']) ?>" data-location="<?= clean($wp['location']) ?>"
                  data-address="<?= clean($wp['address']) ?>" <?= $appt['woo_product_name'] === $wp['name'] ? 'selected' : '' ?>>
                  <?= clean($wp['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>

        <!-- Location -->
        <div style="margin-bottom:10px">
          <label style="display:block;font-size:11px;color:var(--muted);margin-bottom:4px">Location</label>
          <?php $currentLocation = !empty($appt['training_location']) ? $appt['training_location'] : ($appt['location'] ?? ''); ?>
          <input type="text" name="training_location" id="sched-location" value="<?= clean($currentLocation) ?>"
            placeholder="e.g. London, Manchester, Online" readonly
            style="width:100%;font-size:13px;background:var(--bg);color:var(--muted);cursor:default">
        </div>

        <!-- Address -->
        <div style="margin-bottom:10px">
          <label style="display:block;font-size:11px;color:var(--muted);margin-bottom:4px">Address</label>
          <textarea name="training_address" id="sched-address" rows="2" placeholder="Full venue address..." readonly
            style="width:100%;font-size:13px;resize:none;background:var(--bg);color:var(--muted);cursor:default"><?= clean($appt['training_address'] ?? '') ?></textarea>
        </div>

        <!-- Status + submit -->
        <div style="display:flex;gap:8px;align-items:flex-end">
          <div style="flex:1">
            <label style="display:block;font-size:11px;color:var(--muted);margin-bottom:4px">Status</label>
            <select name="status" style="width:100%;font-size:13px">
              <?php foreach (['pending', 'paid', 'confirmed', 'attended', 'cancelled', 'refunded', 'no-show'] as $s): ?>
                <option value="<?= $s ?>" <?= $appt['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <button type="submit" class="btn btn-primary btn-sm" style="padding:8px 16px">Update Schedule</button>
        </div>
      </form>
    </div>

    <?php if ($wooProductsList): ?>
      <script>
        (function () {
          var products = {};
          <?php foreach ($wooProductsList as $wp): ?>
            products[<?= json_encode($wp['name']) ?>] = {
              location: <?= json_encode($wp['location']) ?>,
              address: <?= json_encode($wp['address']) ?>
            };
          <?php endforeach; ?>

          var sel = document.getElementById('sched-product');
          var loc = document.getElementById('sched-location');
          var addr = document.getElementById('sched-address');
          if (!sel) return;

          sel.addEventListener('change', function () {
            var p = products[this.value];
            if (p) {
              if (p.location) loc.value = p.location;
              if (p.address) addr.value = p.address;
            }
          });
        }());
      </script>
    <?php endif; ?>
  </div>

  <!-- Student Info -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Student Details</span>
      <a href="lead_view.php?id=<?= $appt['lead_id'] ?>" class="btn btn-secondary btn-sm">View Profile →</a>
    </div>

    <div style="display:flex;align-items:center;gap:14px;margin-bottom:18px">
      <div
        style="width:48px;height:48px;background:linear-gradient(135deg,var(--teal),#2dd4bf);border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:18px;color:white;font-weight:700;flex-shrink:0">
        <?= strtoupper(substr($appt['student_name'], 0, 1)) ?>
      </div>
      <div>
        <div style="font-weight:600;font-size:16px"><?= clean($appt['student_name']) ?></div>
        <div style="color:var(--muted);font-size:13px"><?= clean($appt['email']) ?></div>
      </div>
    </div>

    <div class="two-col-grid" style="gap:12px;font-size:14px">
      <div><span
          style="color:var(--muted);font-size: 12px;display:block">PHONE</span><?= clean($appt['phone'] ?: '—') ?></div>
      <div><span
          style="color:var(--muted);font-size: 12px;display:block">GENDER</span><?= clean($appt['gender'] ?: '—') ?>
      </div>
      <div><span
          style="color:var(--muted);font-size: 12px;display:block">QUALIFICATION</span><?= clean($appt['qualification'] ?: '—') ?>
      </div>
      <div><span
          style="color:var(--muted);font-size: 12px;display:block">EXPERIENCE</span><?= clean($appt['experience'] ?: '—') ?>
      </div>
      <div style="grid-column:1/-1"><span style="color:var(--muted);font-size: 12px;display:block;text-transform:uppercase;letter-spacing:0.04em">BILLING ADDRESS</span>
        <?php 
            $addrParts = [$appt['address_line1'], $appt['city'], $appt['postcode']];
            echo clean(implode(', ', array_filter($addrParts)) ?: '—');
        ?>
      </div>
      
      <?php 
      // Check for shipping address — appointment columns first, then lead shipping as fallback
      $hasShip = false;
      if (!empty($appt['appt_ship_addr1'])) {
          $sAddrParts = [$appt['appt_ship_addr1'], $appt['appt_ship_addr2'] ?? '', $appt['appt_ship_city'] ?? '', $appt['appt_ship_county'] ?? '', $appt['appt_ship_postcode'] ?? '', $appt['appt_ship_country'] ?? ''];
          $shipPhone = $appt['appt_ship_phone'] ?: ($appt['lead_ship_phone'] ?? '');
          $hasShip = true;
      } else if (!empty($appt['lead_ship_addr1'])) {
          $sAddrParts = [$appt['lead_ship_addr1'], $appt['lead_ship_addr2'] ?? '', $appt['lead_ship_city'] ?? '', $appt['lead_ship_county'] ?? '', $appt['lead_ship_postcode'] ?? '', $appt['lead_ship_country'] ?? ''];
          $shipPhone = $appt['lead_ship_phone'] ?? '';
          $hasShip = true;
      }
      
      if ($hasShip): 
      ?>
      <div style="grid-column:1/-1;margin-top:4px"><span style="color:var(--muted);font-size: 12px;display:block;text-transform:uppercase;letter-spacing:0.04em">SHIPPING ADDRESS</span>
        <?php 
            echo clean(implode(', ', array_filter($sAddrParts))) ?: '—';
            if (!empty($shipPhone)) {
                echo '<br><span style="color:var(--muted);font-size:12px">📞 ' . clean($shipPhone) . '</span>';
            }
        ?>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Update Log -->
  <div class="card" style="margin-top:16px">
    <div class="card-header">
      <span class="card-title">Update Log</span>
      <?php if ($apptActivity): ?>
        <span style="font-size:12px;color:var(--muted)"><?= count($apptActivity) ?>
          entr<?= count($apptActivity) === 1 ? 'y' : 'ies' ?></span>
      <?php endif; ?>
    </div>

    <?php if (!$apptActivity): ?>
      <div style="padding:24px;text-align:center;color:var(--muted);font-size:13px">
        No updates recorded for this appointment yet.
      </div>
    <?php else: ?>
      <div style="display:flex;flex-direction:column;gap:0;max-height:380px;overflow-y:auto">
        <?php foreach ($apptActivity as $i => $log): ?>
          <div style="padding:12px 0;<?= $i < count($apptActivity) - 1 ? 'border-bottom:1px solid var(--border)' : '' ?>">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:4px">
              <span style="font-weight:600;font-size:13px;color:var(--navy)"><?= clean($log['action']) ?></span>
              <span
                style="font-size:11px;color:var(--muted);white-space:nowrap"><?= formatDateTime($log['created_at']) ?></span>
            </div>
            <?php if (!empty($log['description'])): ?>
              <div style="font-size:12px;color:var(--slate);line-height:1.5;word-break:break-word">
                <?= clean($log['description']) ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($log['created_by']) && $log['created_by'] !== 'system'): ?>
              <div style="font-size:11px;color:var(--muted);margin-top:4px">by <?= clean($log['created_by']) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php
// ── Email notification confirmation modal ─────────────────────────────────────
$emailCheck = $_SESSION['email_check_pending'] ?? null;
if ($emailCheck && (int)$emailCheck['appt_id'] === $id):
  $hasPending = !empty($emailCheck['existing_pending']);
  $hasRules   = !empty($emailCheck['matching_rules']);
?>
<div id="email-modal-backdrop" style="position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1000;display:flex;align-items:center;justify-content:center">
  <div style="background:white;border-radius:14px;width:500px;max-width:94vw;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="padding:18px 22px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
      <div style="font-size:15px;font-weight:700;color:var(--navy)" id="em-title">
        <?= $hasPending ? 'Existing Scheduled Emails' : 'Send Email Notification?' ?>
      </div>
      <form method="POST" style="margin:0">
        <input type="hidden" name="email_action" value="skip_send">
        <button type="submit" style="background:none;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 4px;line-height:1">×</button>
      </form>
    </div>
    <div style="padding:18px 22px;max-height:50vh;overflow-y:auto">

      <?php if ($hasPending): ?>
      <!-- Step 1: Existing pending emails -->
      <div id="em-step-pending">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          This booking has <strong><?= count($emailCheck['existing_pending']) ?></strong> email(s) already scheduled:
        </p>
        <?php foreach ($emailCheck['existing_pending'] as $p): ?>
        <div style="border:1px solid var(--border);border-radius:8px;padding:10px 14px;font-size:12px;margin-bottom:8px">
          <div style="font-weight:600;color:var(--navy)"><?= clean($p['template_title']) ?></div>
          <?php if (!empty($p['rule_name'])): ?>
          <div style="color:var(--muted);margin-top:2px"><?= clean($p['rule_name']) ?></div>
          <?php endif; ?>
          <?php if (!empty($p['triggered_status'])): ?>
          <div style="margin-top:4px">
            <span style="display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;background:#fef3c730;color:#d97706;border:1px solid #fde68a;font-weight:600">
              Status: <?= clean($p['triggered_status']) ?>
            </span>
          </div>
          <?php endif; ?>
          <?php if (!empty($p['scheduled_at'])): ?>
          <div style="color:var(--muted);font-size:11px;margin-top:4px">Scheduled: <?= clean($p['scheduled_at']) ?></div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if ($hasRules): ?>
      <!-- Step 2: New rules that match -->
      <div id="em-step-rules" style="<?= $hasPending ? 'display:none' : '' ?>">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          The following email rule(s) match the new status <strong><?= clean(ucfirst(str_replace('-', ' ', $emailCheck['status']))) ?></strong>:
        </p>
        <?php foreach ($emailCheck['matching_rules'] as $r): ?>
        <div style="border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;font-size:12px;background:#f0fdf4;margin-bottom:8px">
          <div style="font-weight:600;color:#166534"><?= clean($r['template_title']) ?></div>
          <div style="color:#15803d;margin-top:2px"><?= clean($r['rule_name']) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Footer buttons -->
    <div style="padding:14px 22px;border-top:1px solid var(--border);display:flex;gap:8px;justify-content:flex-end" id="em-footer">

      <?php if ($hasPending): ?>
      <!-- Step 1 buttons -->
      <div id="em-btns-pending" style="display:flex;gap:8px;width:100%">
        <form method="POST" style="margin:0;margin-right:auto">
          <input type="hidden" name="email_action" value="cancel_pending">
          <input type="hidden" name="cancel_queue_ids" value="<?= htmlspecialchars(json_encode(array_column($emailCheck['existing_pending'], 'id'))) ?>">
          <?php if ($hasRules): ?>
          <button type="button" class="btn btn-danger btn-sm" onclick="cancelAndShowRules()">Cancel Previous & Continue</button>
          <?php else: ?>
          <button type="submit" class="btn btn-danger btn-sm">Cancel Previous Emails</button>
          <?php endif; ?>
        </form>
        <?php if ($hasRules): ?>
        <button type="button" class="btn btn-secondary btn-sm" onclick="showRulesStep()">Keep Previous & Continue</button>
        <?php else: ?>
        <form method="POST" style="margin:0">
          <input type="hidden" name="email_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Keep & Close</button>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($hasRules): ?>
      <!-- Step 2 buttons -->
      <div id="em-btns-rules" style="display:<?= $hasPending ? 'none' : 'flex' ?>;gap:8px">
        <form method="POST" style="margin:0">
          <input type="hidden" name="email_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Do Not Send</button>
        </form>
        <form method="POST" style="margin:0">
          <input type="hidden" name="email_action" value="confirm_send">
          <input type="hidden" name="send_appt_id" value="<?= $emailCheck['appt_id'] ?>">
          <input type="hidden" name="send_status" value="<?= clean($emailCheck['status']) ?>">
          <button type="submit" class="btn btn-primary btn-sm">Send Notification</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if ($hasPending && $hasRules): ?>
<script>
function showRulesStep() {
    document.getElementById('em-step-pending').style.display = 'none';
    document.getElementById('em-btns-pending').style.display = 'none';
    document.getElementById('em-step-rules').style.display = '';
    document.getElementById('em-btns-rules').style.display = 'flex';
    document.getElementById('em-title').textContent = 'Send Email Notification?';
}
function cancelAndShowRules() {
    // Submit cancel via AJAX, then show rules step
    var form = document.querySelector('#em-btns-pending form');
    var ids = form.querySelector('[name=cancel_queue_ids]').value;
    fetch('appointment_view.php?id=<?= $id ?>', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'email_action=cancel_pending&cancel_queue_ids=' + encodeURIComponent(ids)
    }).then(function() { showRulesStep(); }).catch(function() { showRulesStep(); });
}
</script>
<?php endif; ?>

<?php endif; // end email_check_pending ?>

<?php
// ── SMS notification confirmation modal ───────────────────────────────────────
// Only show when email modal is NOT active — modals are shown sequentially,
// never at the same time. Email goes first; SMS appears on the next page load.
$smsCheck = $_SESSION['sms_check_pending'] ?? null;
$emailModalActive = !empty($_SESSION['email_check_pending'])
                    && (int)($_SESSION['email_check_pending']['appt_id'] ?? 0) === $id;
if ($smsCheck && (int)$smsCheck['appt_id'] === $id && !$emailModalActive):
  $smsHasPending = !empty($smsCheck['existing_pending']);
  $smsHasRules   = !empty($smsCheck['matching_rules']);
?>
<div id="sms-modal-backdrop" style="position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1010;display:flex;align-items:center;justify-content:center">
  <div style="background:white;border-radius:14px;width:500px;max-width:94vw;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="padding:18px 22px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
      <div style="font-size:15px;font-weight:700;color:var(--navy)" id="sms-title">
        <?= $smsHasPending ? 'Existing Scheduled SMS' : 'Send SMS Notification?' ?>
      </div>
      <form method="POST" style="margin:0">
        <input type="hidden" name="sms_action" value="skip_send">
        <button type="submit" style="background:none;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 4px;line-height:1">×</button>
      </form>
    </div>
    <div style="padding:18px 22px;max-height:50vh;overflow-y:auto">

      <?php if ($smsHasPending): ?>
      <!-- Step 1: Existing pending SMS -->
      <div id="sms-step-pending">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          This booking has <strong><?= count($smsCheck['existing_pending']) ?></strong> SMS already scheduled:
        </p>
        <?php foreach ($smsCheck['existing_pending'] as $p): ?>
        <div style="border:1px solid var(--border);border-radius:8px;padding:10px 14px;font-size:12px;margin-bottom:8px">
          <div style="font-weight:600;color:var(--navy)"><?= clean($p['template_name']) ?></div>
          <?php if (!empty($p['rule_name'])): ?>
          <div style="color:var(--muted);margin-top:2px"><?= clean($p['rule_name']) ?></div>
          <?php endif; ?>
          <?php if (!empty($p['triggered_status'])): ?>
          <div style="margin-top:4px">
            <span style="display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;background:#fef3c730;color:#d97706;border:1px solid #fde68a;font-weight:600">
              Status: <?= clean($p['triggered_status']) ?>
            </span>
          </div>
          <?php endif; ?>
          <?php if (!empty($p['scheduled_at'])): ?>
          <div style="color:var(--muted);font-size:11px;margin-top:4px">Scheduled: <?= clean($p['scheduled_at']) ?></div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if ($smsHasRules): ?>
      <!-- Step 2: New rules that match -->
      <div id="sms-step-rules" style="<?= $smsHasPending ? 'display:none' : '' ?>">
        <p style="font-size:13px;color:var(--slate);margin:0 0 12px">
          The following SMS rule(s) match the new status <strong><?= clean(ucfirst(str_replace('-', ' ', $smsCheck['status']))) ?></strong>:
        </p>
        <?php foreach ($smsCheck['matching_rules'] as $r): ?>
        <div style="border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;font-size:12px;background:#f0fdf4;margin-bottom:8px">
          <div style="font-weight:600;color:#166534"><?= clean($r['template_name']) ?></div>
          <div style="color:#15803d;margin-top:2px"><?= clean($r['rule_name']) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Footer buttons -->
    <div style="padding:14px 22px;border-top:1px solid var(--border);display:flex;gap:8px;justify-content:flex-end" id="sms-footer">

      <?php if ($smsHasPending): ?>
      <!-- Step 1 buttons -->
      <div id="sms-btns-pending" style="display:flex;gap:8px;width:100%">
        <form method="POST" style="margin:0;margin-right:auto">
          <input type="hidden" name="sms_action" value="cancel_pending">
          <input type="hidden" name="cancel_queue_ids" value="<?= htmlspecialchars(json_encode(array_column($smsCheck['existing_pending'], 'id'))) ?>">
          <?php if ($smsHasRules): ?>
          <button type="button" class="btn btn-danger btn-sm" onclick="smsCancelAndShowRules()">Cancel Previous & Continue</button>
          <?php else: ?>
          <button type="submit" class="btn btn-danger btn-sm">Cancel Previous SMS</button>
          <?php endif; ?>
        </form>
        <?php if ($smsHasRules): ?>
        <button type="button" class="btn btn-secondary btn-sm" onclick="smsShowRulesStep()">Keep Previous & Continue</button>
        <?php else: ?>
        <form method="POST" style="margin:0">
          <input type="hidden" name="sms_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Keep & Close</button>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($smsHasRules): ?>
      <!-- Step 2 buttons -->
      <div id="sms-btns-rules" style="display:<?= $smsHasPending ? 'none' : 'flex' ?>;gap:8px">
        <form method="POST" style="margin:0">
          <input type="hidden" name="sms_action" value="skip_send">
          <button type="submit" class="btn btn-secondary btn-sm">Do Not Send</button>
        </form>
        <form method="POST" style="margin:0">
          <input type="hidden" name="sms_action" value="confirm_send">
          <input type="hidden" name="send_appt_id" value="<?= (int)$smsCheck['appt_id'] ?>">
          <input type="hidden" name="send_status" value="<?= clean($smsCheck['status']) ?>">
          <button type="submit" class="btn btn-primary btn-sm">Send Notification</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if ($smsHasPending && $smsHasRules): ?>
<script>
function smsShowRulesStep() {
    document.getElementById('sms-step-pending').style.display = 'none';
    document.getElementById('sms-btns-pending').style.display = 'none';
    document.getElementById('sms-step-rules').style.display = '';
    document.getElementById('sms-btns-rules').style.display = 'flex';
    document.getElementById('sms-title').textContent = 'Send SMS Notification?';
}
function smsCancelAndShowRules() {
    var form = document.querySelector('#sms-btns-pending form');
    var ids = form.querySelector('[name=cancel_queue_ids]').value;
    fetch('appointment_view.php?id=<?= $id ?>', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'sms_action=cancel_pending&cancel_queue_ids=' + encodeURIComponent(ids)
    }).then(function() { smsShowRulesStep(); }).catch(function() { smsShowRulesStep(); });
}
</script>
<?php endif; ?>

<?php endif; // end sms_check_pending ?>

<?php
// ── SMS history for this appointment ─────────────────────────────────────────
$smsHistory = [];
try {
  $shStmt = $db->prepare("
      SELECT q.id, q.event_key, q.status, q.rendered_message,
             q.phone_number, q.scheduled_at, q.sent_at, q.error_message, q.attempts,
             COALESCE(t.name, '(deleted)') AS template_name
      FROM   sms_queue q
      LEFT   JOIN sms_templates t ON t.id = q.template_id
      WHERE  q.entity_type = 'appointment' AND q.entity_id = ?
      ORDER  BY q.created_at DESC
      LIMIT  30
  ");
  $shStmt->execute([$id]);
  $smsHistory = $shStmt->fetchAll();
} catch (Throwable $e) {
  $smsHistory = [];
}
if ($smsHistory):
?>
<div class="card" style="margin-top:16px">
  <div class="card-header">
    <span class="card-title">SMS History</span>
    <span style="font-size:12px;color:var(--muted)"><?= count($smsHistory) ?> message(s)</span>
  </div>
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
        </tr>
      </thead>
      <tbody>
        <?php foreach ($smsHistory as $sh):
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
          <td style="max-width:220px;font-size:12px;color:var(--slate);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"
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
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; // end smsHistory ?>

<?php renderFooter(); ?>

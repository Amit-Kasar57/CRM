<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();

// Ensure archived column exists (no-op after first run)
try { $db->exec("ALTER TABLE appointments ADD COLUMN archived TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}

// ── Handle archive booking ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['archive_appointment']) || isset($_POST['unarchive_appointment']) || isset($_POST['delete_appointment']))
    && ($_currentUser['role'] ?? '') === 'admin') {
    $appt_id = (int)($_POST['appt_id'] ?? 0);
    if ($appt_id) {
        $r = $db->prepare("SELECT lead_id FROM appointments WHERE id=?");
        $r->execute([$appt_id]);
        $r = $r->fetch();
        if (isset($_POST['delete_appointment'])) {
            if ($r) logActivity($r['lead_id'], $appt_id, 'Booking Deleted', 'Booking permanently deleted from schedule view');
            try { $db->prepare("DELETE FROM email_queue WHERE appointment_id=? AND status='pending'")->execute([$appt_id]); } catch (Exception $e) {}
            $db->prepare("DELETE FROM appointments WHERE id=?")->execute([$appt_id]);
        } else {
            $archived = isset($_POST['archive_appointment']) ? 1 : 0;
            $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE id=?")
               ->execute([$archived, $appt_id]);
            if ($archived) {
                try { $db->prepare("DELETE FROM email_queue WHERE appointment_id=? AND status='pending'")->execute([$appt_id]); } catch (Exception $e) {}
            }
            if ($r) {
                logActivity(
                    $r['lead_id'],
                    $appt_id,
                    $archived ? 'Booking Archived' : 'Booking Unarchived',
                    $archived ? 'Booking archived from schedule view' : 'Booking restored from archived schedule view'
                );
            }
        }
    }
    header('Location: appointments.php?' . http_build_query(array_filter([
        'view'     => $_POST['view']     ?? '',
        'location' => $_POST['location'] ?? '',
        'course'   => $_POST['course']   ?? '',
        'status'   => $_POST['status_filter'] ?? '',
        'from'     => $_POST['from']     ?? '',
        'to'       => $_POST['to']       ?? '',
    ])));
    exit;
}

// ── Handle attendance status update (AJAX + form) ────────────────────────
// ── Cancel pending SMS AJAX endpoint ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_pending_sms']) && !empty($_POST['ajax'])) {
    require_once __DIR__ . '/includes/sms_trigger.php';
    $queueIds = json_decode($_POST['queue_ids'] ?? '[]', true) ?: [];
    $cancelled = cancelPendingSms($db, $queueIds);
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'cancelled' => $cancelled]);
    exit;
}

// ── Cancel pending emails AJAX endpoint ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_pending']) && !empty($_POST['ajax'])) {
    require_once __DIR__ . '/includes/email_trigger.php';
    $queueIds = json_decode($_POST['queue_ids'] ?? '[]', true) ?: [];
    $cancelled = cancelPendingEmails($db, $queueIds);
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'cancelled' => $cancelled]);
    exit;
}

// ── Confirm email send AJAX endpoint ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_email_send']) && !empty($_POST['ajax'])) {
    require_once __DIR__ . '/includes/email_trigger.php';
    $appt_id   = (int)($_POST['appt_id'] ?? 0);
    $newStatus = trim($_POST['status'] ?? '');
    $queued    = 0;
    if ($appt_id && $newStatus) {
        // Force resend = true so dedup doesn't block (user has explicitly confirmed)
        $tr = triggerEmailsOnStatusChange($db, $appt_id, $newStatus, true);
        $queued = $tr['queued'];
    }
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'queued' => $queued]);
    exit;
}

// ── Confirm SMS send AJAX endpoint ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_sms_send']) && !empty($_POST['ajax'])) {
    require_once __DIR__ . '/includes/sms_trigger.php';
    $appt_id   = (int)($_POST['appt_id'] ?? 0);
    $newStatus = trim($_POST['status'] ?? '');
    $queued    = 0;
    if ($appt_id && $newStatus) {
        $tr = triggerSmsOnStatusChange($db, $appt_id, $newStatus, true);
        $queued = $tr['queued'];
    }
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'queued' => $queued]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_attendance'])) {
    $appt_id   = (int)($_POST['appt_id'] ?? 0);
    $newStatus = trim($_POST['status'] ?? '');
    $allowed   = ['pending','paid','confirmed','attended','cancelled','refunded','no-show'];

    $statusChanged = false;
    $checkResult   = ['matching_rules' => [], 'existing_pending' => []];
    $smsResult     = ['matching_rules' => [], 'existing_pending' => []];

    if ($appt_id && in_array($newStatus, $allowed)) {
        // Fetch old status before updating
        $prevStmt = $db->prepare("SELECT lead_id, status FROM appointments WHERE id=?");
        $prevStmt->execute([$appt_id]);
        $prevRow = $prevStmt->fetch();

        $db->prepare("UPDATE appointments SET status=?, updated_at=NOW() WHERE id=?")
           ->execute([$newStatus, $appt_id]);

        if ($prevRow) {
            logActivity($prevRow['lead_id'], $appt_id, 'Attendance Updated', 'Status set to: ' . ucfirst($newStatus));

            if ($prevRow['status'] !== $newStatus) {
                $statusChanged = true;
                // Record status_changed_at for cron forward-only scoping
                try { $db->prepare("UPDATE appointments SET status_changed_at=NOW() WHERE id=?")->execute([$appt_id]); } catch (Throwable $e) {}

                // Check email + SMS rules — DON'T queue yet, let admin confirm
                require_once __DIR__ . '/includes/email_trigger.php';
                $checkResult = checkEmailsForStatusChange($db, $appt_id, $newStatus);

                require_once __DIR__ . '/includes/sms_trigger.php';
                $smsResult = checkSmsForStatusChange($db, $appt_id, $newStatus);
            }
        }
    }

    if (!empty($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode([
            'success'              => true,
            'status_changed'       => $statusChanged,
            'matching_rules'       => $checkResult['matching_rules'],
            'existing_pending'     => $checkResult['existing_pending'],
            'sms_matching_rules'   => $smsResult['matching_rules'],
            'sms_existing_pending' => $smsResult['existing_pending'],
        ]);
        exit;
    }
    header('Location: appointments.php?' . http_build_query(array_filter([
        'view'     => $_POST['view']     ?? '',
        'location' => $_POST['location'] ?? '',
        'course'   => $_POST['course']   ?? '',
        'status'   => $_POST['status_filter'] ?? '',
        'from'     => $_POST['from']     ?? '',
        'to'       => $_POST['to']       ?? '',
    ])));
    exit;
}

// ── Filters ──────────────────────────────────────────────────────────────
$view         = $_GET['view']     ?? 'upcoming';   // today | upcoming | past | all
$location     = trim($_GET['location'] ?? '');
$courseFilter  = trim($_GET['course'] ?? '');
$from         = $_GET['from'] ?? '';
$to           = $_GET['to']   ?? '';
$search       = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');  // '' = default (hide cancelled/refunded/archived)

// ── Build WHERE ──────────────────────────────────────────────────────────
$where  = [];
$params = [];

// Status / archived filtering
if ($statusFilter === 'archived') {
    // Show only archived bookings (any status)
    $where[] = 'a.archived = 1';
} elseif ($statusFilter !== '') {
    // Specific status chosen — show non-archived with that status
    $where[] = '(a.archived IS NULL OR a.archived = 0)';
    $where[] = 'a.status = ?';
    $params[] = $statusFilter;
} else {
    // Default: hide cancelled, refunded, and archived
    $where[] = 'a.status NOT IN (\'cancelled\',\'refunded\')';
    $where[] = '(a.archived IS NULL OR a.archived = 0)';
}

// View: today / upcoming / past / all
if ($view === 'today') {
    $where[]  = 'a.appointment_date = CURDATE()';
} elseif ($view === 'upcoming') {
    $where[]  = '(a.appointment_date >= CURDATE() OR a.appointment_date IS NULL)';
} elseif ($view === 'past') {
    $where[]  = 'a.appointment_date < CURDATE()';
}
// Date range overrides view
if ($from) { $where[] = 'a.appointment_date >= ?'; $params[] = $from; }
if ($to)   { $where[] = 'a.appointment_date <= ?'; $params[] = $to;   }

if ($location) {
    $where[]  = '(a.training_location = ? OR ((a.training_location IS NULL OR a.training_location = \'\') AND c.location = ?))';
    array_push($params, $location, $location);
}
if ($courseFilter) {
    $where[]  = '(a.woo_product_name = ? OR ((a.woo_product_name IS NULL OR a.woo_product_name = \'\') AND c.name = ?))';
    array_push($params, $courseFilter, $courseFilter);
}
if ($search) {
    $where[]  = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR a.woo_order_id LIKE ?)';
    $s = "%$search%";
    array_push($params, $s, $s, $s, $s, $s);
}

$whereSQL = implode(' AND ', $where);

// ── Stats (always across all statuses for summary) ───────────────────────
$stats = $db->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN a.appointment_date >= CURDATE() AND a.status NOT IN ('cancelled','refunded') THEN 1 ELSE 0 END) AS upcoming,
        SUM(CASE WHEN a.status = 'attended' THEN 1 ELSE 0 END) AS attended,
        SUM(CASE WHEN a.status = 'no-show'  THEN 1 ELSE 0 END) AS no_show,
        COALESCE(SUM(CASE WHEN a.status NOT IN ('cancelled','refunded') THEN a.amount_paid ELSE 0 END), 0) AS revenue
    FROM appointments a
")->fetch();

// ── All locations and courses for filter dropdowns ───────────────────────
$locations = $db->query("
    SELECT DISTINCT loc FROM (
        SELECT training_location AS loc FROM appointments WHERE training_location IS NOT NULL AND training_location != ''
        UNION
        SELECT location AS loc FROM courses WHERE location IS NOT NULL AND location != ''
    ) as tmp ORDER BY loc
")->fetchAll(PDO::FETCH_COLUMN);

$courses = $db->query("
    SELECT DISTINCT cname FROM (
        SELECT woo_product_name AS cname FROM appointments WHERE woo_product_name IS NOT NULL AND woo_product_name != ''
        UNION
        SELECT name AS cname FROM courses WHERE is_active=1 AND name IS NOT NULL AND name != ''
    ) as tmp ORDER BY cname
")->fetchAll(PDO::FETCH_COLUMN);

// ── Main query ───────────────────────────────────────────────────────────
$sql = "
    SELECT
        a.id, a.appointment_ref, a.woo_order_id, a.appointment_date, a.appointment_time,
        a.duration, a.status, a.amount_paid, a.transaction_fee, a.payment_method,
        a.payment_date, a.woo_order_status,
        a.training_location, a.training_address, a.woo_product_name,
        COALESCE(a.archived, 0) AS archived,
        COALESCE(a.course_type, c.course_type) AS course_type,
        c.name  AS course_name,
        c.location,
        l.id    AS lead_id,
        l.first_name, l.last_name, l.email, l.phone,
        l.qualification, l.experience,
        a.shipping_first_name, a.shipping_last_name,
        a.shipping_address_line1 AS appt_ship_addr1,
        a.shipping_city AS appt_ship_city,
        a.shipping_postcode AS appt_ship_postcode,
        l.shipping_address_line1, l.shipping_city, l.shipping_postcode
    FROM appointments a
    JOIN leads   l ON l.id  = a.lead_id
    JOIN courses c ON c.id  = a.course_id
    WHERE $whereSQL
    ORDER BY
        CASE WHEN a.appointment_date IS NULL THEN 1 ELSE 0 END,
        a.appointment_date " . ($view === 'past' ? 'DESC' : 'ASC') . ",
        COALESCE(NULLIF(a.training_location,''), c.location, '') ASC,
        a.appointment_time ASC
";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// ── Group by date ─────────────────────────────────────────────────────────
$grouped = [];
foreach ($rows as $r) {
    $key = $r['appointment_date'] ?: 'no-date';
    $grouped[$key][] = $r;
}

// Attendance status options
$attendanceStatuses = [
    'pending'   => ['⏳ Pending',   '#f59e0b'],
    'paid'      => ['💳 Paid',      '#3b82f6'],
    'confirmed' => ['✅ Confirmed', '#0d9488'],
    'attended'  => ['🎓 Attended',  '#10b981'],
    'no-show'   => ['❌ No Show',   '#ef4444'],
    'cancelled' => ['🚫 Cancelled', '#94a3b8'],
    'refunded'  => ['↩ Refunded',  '#8b5cf6'],
];

renderHeader('Course Schedule', 'appointments');
?>

<!-- Stats Bar -->
<div class="stats-grid">
  <div class="stat-card teal">
    <div class="stat-label">Total Bookings</div>
    <div class="stat-value"><?= (int)$stats['total'] ?></div>
  </div>
  <div class="stat-card blue">
    <div class="stat-label">Upcoming</div>
    <div class="stat-value"><?= (int)$stats['upcoming'] ?></div>
  </div>
  <div class="stat-card green">
    <div class="stat-label">Attended</div>
    <div class="stat-value"><?= (int)$stats['attended'] ?></div>
  </div>
  <div class="stat-card orange">
    <div class="stat-label">No Shows</div>
    <div class="stat-value"><?= (int)$stats['no_show'] ?></div>
  </div>
  <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
  <div class="stat-card purple">
    <div class="stat-label">Total Revenue</div>
    <div class="stat-value" style="font-size:18px"><?= formatMoney($stats['revenue']) ?></div>
  </div>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-header">
    <span class="card-title">Course Schedule</span>
    <a href="appointment_add.php" class="btn btn-primary btn-sm">+ New Booking</a>
  </div>

  <!-- Filters -->
  <form method="GET">
    <div class="filter-row">

      <!-- View dropdown (Today / Upcoming / Past / All) -->
      <select name="view" class="filter-select" style="width:140px" onchange="this.form.submit()">
        <?php foreach (['today'=>'Today','upcoming'=>'Upcoming','past'=>'Past','all'=>'All'] as $v=>$label): ?>
        <option value="<?= $v ?>" <?= $view===$v ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>

      <!-- Status filter -->
      <?php
      $statusOptions = [
          ''          => 'All Statuses',
          'pending'   => '⏳ Pending',
          'paid'      => '💳 Paid',
          'confirmed' => '✅ Confirmed',
          'attended'  => '🎓 Attended',
          'no-show'   => '❌ No Show',
          'cancelled' => '🚫 Cancelled',
          'refunded'  => '↩ Refunded',
          'archived'  => '🗄 Archived',
      ];
      ?>
      <select name="status" class="filter-select" style="width:150px" onchange="this.form.submit()">
        <?php foreach ($statusOptions as $sVal => $sLabel): ?>
        <option value="<?= $sVal ?>" <?= $statusFilter===$sVal ? 'selected' : '' ?>><?= $sLabel ?></option>
        <?php endforeach; ?>
      </select>

      <!-- Search -->
      <input type="text" name="search" value="<?= clean($search) ?>"
             placeholder="Search name, email, order #..."
             class="filter-input" style="max-width:260px">

      <!-- All Locations -->
      <select name="location" class="filter-select" style="width:130px">
        <option value="">All Locations</option>
        <?php foreach ($locations as $loc): ?>
        <option value="<?= clean($loc) ?>" <?= $location===$loc?'selected':'' ?>><?= clean($loc) ?></option>
        <?php endforeach; ?>
      </select>

      <!-- All Courses -->
      <select name="course" class="filter-select" style="width:150px">
        <option value="">All Courses</option>
        <?php foreach ($courses as $cname): ?>
        <option value="<?= clean($cname) ?>" <?= $courseFilter===$cname?'selected':'' ?>><?= clean($cname) ?></option>
        <?php endforeach; ?>
      </select>

      <!-- Date range -->
      <div class="date-range">
        <input type="date" name="from" value="<?= clean($from) ?>" class="filter-input">
        <span class="date-range-sep">to</span>
        <input type="date" name="to" value="<?= clean($to) ?>" class="filter-input">
      </div>

      <!-- Filter & Clear buttons -->
      <button type="submit" class="btn btn-primary" style="height:40px;white-space:nowrap">Filter</button>
      <?php if ($search || $location || $courseFilter || $from || $to || $statusFilter): ?>
        <a href="appointments.php?view=<?= $view ?>" class="btn btn-secondary" style="height:40px;white-space:nowrap">✕ Clear</a>
      <?php endif; ?>

    </div>
  </form>

  <?php if (empty($rows)): ?>
  <div class="empty-state">
    <div class="icon">📅</div>
    <h3>No bookings found</h3>
    <p><?= ($search||$location||$courseFilter||$from||$to||$statusFilter) ? 'Try adjusting your filters.' : 'No '.$view.' bookings.' ?></p>
  </div>

  <?php else: ?>

  <?php $today = date('Y-m-d'); ?>
  <?php foreach ($grouped as $date => $bookings): ?>

    <!-- Date Group Header -->
    <?php
    $isToday    = ($date === $today);
    $isPast     = ($date !== 'no-date' && $date < $today);
    $isFuture   = ($date !== 'no-date' && $date > $today);
    $dateLabel  = $date === 'no-date'
                    ? '📋 Date Not Set'
                    : ($isToday ? '📍 Today — ' . date('l, d F, Y', strtotime($date))
                    : ($isPast  ? date('l, d F, Y', strtotime($date))
                                : '📅 ' . date('l, d F, Y', strtotime($date))));
    $daysAway   = $date !== 'no-date' ? (int)((strtotime($date) - strtotime($today)) / 86400) : null;
    ?>

    <div style="margin-bottom:28px">
      <div style="display:flex;align-items:center;gap:12px;margin-bottom:10px">
        <div style="font-size:13px;font-weight:700;color:<?= $isToday?'var(--teal)':($isPast?'var(--muted)':'var(--navy)') ?>;
                    letter-spacing:0.02em">
          <?= $dateLabel ?>
        </div>
        <?php if ($daysAway !== null && !$isPast): ?>
          <span style="font-size: 12px;background:<?= $isToday?'var(--teal)':'#eff6ff' ?>;
                       color:<?= $isToday?'white':'#1d4ed8' ?>;padding:2px 8px;border-radius:20px;font-weight:600">
            <?= $isToday ? 'Today' : 'in '.$daysAway.' day'.($daysAway===1?'':'s') ?>
          </span>
        <?php endif; ?>
        <div style="flex:1;height:1px;background:var(--border)"></div>
        <span style="font-size:12px;color:var(--muted)"><?= count($bookings) ?> student<?= count($bookings)!==1?'s':'' ?></span>
      </div>

      <!-- Bookings table for this date -->
      <div class="table-wrap" style="border:1px solid var(--border);border-radius:12px;overflow:visible">
        <table>
          <thead>
            <tr>
              <?php /* <th style="width:40px">#</th> */ ?>
              <th>Student</th>
              <th>Course</th>
              <th>Location</th>
              <?php /* <th>Time</th> */ ?>
              <th>Course Type</th>
              <?php if (($_currentUser['role'] ?? '') === 'admin'): ?><th>Amount</th><?php endif; ?>
              <th>Order</th>
              <?php /* QUALIFICATION COLUMN HIDDEN — remove this comment to restore:
              <th>Qualification</th>
              */ ?>
              <th style="width:180px">Attendance</th>
              <th style="width:60px"></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($bookings as $i => $b):
              $isArchived = !empty($b['archived']);
            ?>
            <tr id="row-<?= $b['id'] ?>" style="<?= $isArchived ? 'opacity:0.55;' : ($isPast&&$b['status']==='attended' ? 'opacity:0.7;' : '') ?>">

              <?php /* <td style="color:var(--muted-light);font-size:12px;font-weight:600"><?= $i+1 ?></td> */ ?>

              <td>
                <a href="lead_view.php?id=<?= $b['lead_id'] ?>"
                   style="font-weight:600;color:var(--teal);text-decoration:none">
                  <?= clean($b['first_name'].' '.$b['last_name']) ?>
                </a>
                <?php if ($isArchived): ?>
                  <span style="display:inline-block;font-size:10px;font-weight:700;background:#fef2f2;color:#991b1b;
                               border:1px solid #fecaca;padding:1px 6px;border-radius:4px;margin-left:4px;vertical-align:middle">🗄 Archived</span>
                <?php endif; ?>
                <?php /* <br><small style="color:var(--muted)"><?= clean($b['email']) ?></small> */ ?>
                <?php if ($b['phone']): ?>
                <br><small style="color:var(--muted)"><?= clean($b['phone']) ?></small>
                <?php endif; ?>
                <?php
                $sAddr = $b['appt_ship_addr1'] ?: ($b['shipping_address_line1'] ?? '');
                if ($sAddr):
                    $sName = trim(($b['shipping_first_name'] ?? '') . ' ' . ($b['shipping_last_name'] ?? ''));
                    $studentFullName = trim($b['first_name'] . ' ' . $b['last_name']);
                    $sCity = $b['appt_ship_city'] ?: ($b['shipping_city'] ?? '');
                    $sPost = $b['appt_ship_postcode'] ?: ($b['shipping_postcode'] ?? '');
                    $shipParts = array_filter([$sAddr, $sCity, $sPost]);
                ?>
                <br><small style="color:var(--muted-light);font-size:11px;line-height:1.5">
                    📦 <?php if ($sName && $sName !== $studentFullName): ?><strong><?= clean($sName) ?></strong><br>&nbsp;&nbsp;&nbsp;&nbsp;<?php endif; ?><?= clean(implode(', ', $shipParts)) ?>
                </small>
                <?php endif; ?>
              </td>

              <td>
                <?php
                  // Show WooCommerce product name if stored, else CRM course name
                  $display_name = !empty($b['woo_product_name']) ? $b['woo_product_name'] : $b['course_name'];
                  // Prefer training_location (from product attribute) over the course default
                  $list_location = !empty($b['training_location']) ? $b['training_location'] : $b['location'];
                ?>
                <span style="font-weight:500"><?= clean($display_name) ?></span>
              </td>
              
              <td>
                <?php if ($list_location): ?>
                <span style="color:var(--muted)">📍 <?= clean($list_location) ?></span>
                <?php else: ?>
                <span style="color:var(--muted-light)">—</span>
                <?php endif; ?>
              </td>

              <?php /*
              <td style="white-space:nowrap;font-size:13px">
                <?php if (!empty($b['appointment_time']) && $b['appointment_time'] !== '00:00:00'): ?>
                  <strong><?= date('g:i a', strtotime($b['appointment_time'])) ?></strong>
                <?php else: ?>
                  <span style="color:var(--muted-light)">—</span>
                <?php endif; ?>
                <?php if ($b['duration']): ?>
                <br><small style="color:var(--muted)"><?= clean($b['duration']) ?></small>
                <?php endif; ?>
              </td>
              */ ?>

              <td>
                <?php if ($b['course_type']): ?>
                <span style="display:inline-block;font-size:11px;font-weight:700;letter-spacing:0.04em;
                             background:var(--teal);color:#fff;
                             padding:4px 11px;border-radius:6px;white-space:nowrap;
                             text-transform:uppercase;box-shadow:0 1px 3px rgba(13,148,136,.35)">
                  <?= clean($b['course_type']) ?>
                </span>
                <?php else: ?>
                <span style="color:var(--muted-light);font-size:12px">—</span>
                <?php endif; ?>
              </td>

              <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
              <td>
                <strong><?= formatMoney($b['amount_paid']) ?></strong>
                <?php if ($b['payment_method']): ?>
                <br><small style="color:var(--muted)"><?= clean($b['payment_method']) ?></small>
                <?php endif; ?>
              </td>
              <?php endif; ?>

              <td style="font-size:12px;font-family:monospace;color:var(--muted)">
                <?= $b['woo_order_id'] ? '#'.clean($b['woo_order_id']) : '—' ?>
              </td>

              <?php /* QUALIFICATION COLUMN HIDDEN — remove this comment to restore:
              <td style="font-size:12px;color:var(--slate)">
                <?= clean($b['qualification'] ?: '—') ?>
              </td>
              */ ?>

              <!-- Attendance Status Dropdown -->
              <td>
                <select class="attendance-select"
                        data-id="<?= $b['id'] ?>"
                        style="width:100%;padding:6px 8px;border-radius:7px;font-size: 13px;
                               font-family:Poppins,sans-serif;cursor:pointer;
                               border:1.5px solid <?= $attendanceStatuses[$b['status']][1] ?? '#e2e8f0' ?>;
                               background:<?= $attendanceStatuses[$b['status']][1] ?? '#e2e8f0' ?>18;
                               color:<?= $attendanceStatuses[$b['status']][1] ?? 'var(--slate)' ?>;
                               font-weight:600">
                  <?php foreach ($attendanceStatuses as $val => [$label, $color]): ?>
                  <option value="<?= $val ?>" <?= $b['status']===$val?'selected':'' ?>
                          style="color:<?= $color ?>"><?= $label ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="save-indicator-<?= $b['id'] ?>"
                     style="font-size: 12px;color:var(--teal);display:none;margin-top:3px;text-align:center">
                  ✓ Saved
                </div>
              </td>

              <td style="white-space:nowrap">
                <div class="crm-actions-wrap" style="position:relative;display:inline-block">
                  <button class="crm-actions-toggle" style="display:inline-flex;align-items:center;gap:5px;padding:5px 10px;
                       border-radius:7px;background:var(--bg);border:1px solid var(--border);
                       color:var(--slate);cursor:pointer;font-size:12px;font-weight:600;
                       white-space:nowrap" onclick="toggleActionsMenu(this)">
                    Actions <span style="font-size:10px">▾</span>
                  </button>
                  <div class="crm-actions-menu" style="display:none;position:absolute;right:0;top:calc(100% + 4px);
                       min-width:155px;background:#fff;border:1px solid var(--border);
                       border-radius:10px;box-shadow:0 4px 16px rgba(0,0,0,.1);z-index:200;overflow:hidden">
                    <a href="appointment_view.php?id=<?= $b['id'] ?>"
                       style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                              color:var(--slate);text-decoration:none"
                       onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background=''">
                      View
                    </a>
                    <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
                    <div style="height:1px;background:var(--border);margin:2px 0"></div>
                    <?php if ($isArchived): ?>
                    <form method="POST" style="margin:0">
                      <input type="hidden" name="unarchive_appointment" value="1">
                      <input type="hidden" name="appt_id" value="<?= $b['id'] ?>">
                      <input type="hidden" name="view" value="<?= clean($view) ?>">
                      <input type="hidden" name="location" value="<?= clean($location) ?>">
                      <input type="hidden" name="course" value="<?= clean($courseFilter) ?>">
                      <input type="hidden" name="status_filter" value="<?= clean($statusFilter) ?>">
                      <input type="hidden" name="from" value="<?= clean($from) ?>">
                      <input type="hidden" name="to" value="<?= clean($to) ?>">
                      <button type="submit" onclick="return confirm('Restore this booking to the active schedule?')"
                              style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;
                                     font-size:13px;color:#0d9488;background:white;border:0;text-align:left;cursor:pointer"
                              onmouseover="this.style.background='#f0fdfa'" onmouseout="this.style.background='white'">
                        Restore
                      </button>
                    </form>
                    <?php else: ?>
                    <form method="POST" style="margin:0">
                      <input type="hidden" name="archive_appointment" value="1">
                      <input type="hidden" name="appt_id" value="<?= $b['id'] ?>">
                      <input type="hidden" name="view" value="<?= clean($view) ?>">
                      <input type="hidden" name="location" value="<?= clean($location) ?>">
                      <input type="hidden" name="course" value="<?= clean($courseFilter) ?>">
                      <input type="hidden" name="status_filter" value="<?= clean($statusFilter) ?>">
                      <input type="hidden" name="from" value="<?= clean($from) ?>">
                      <input type="hidden" name="to" value="<?= clean($to) ?>">
                      <button type="submit" onclick="return confirm('Archive this booking? It will be hidden from the schedule.')"
                              style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;
                                     font-size:13px;color:#ef4444;background:white;border:0;text-align:left;cursor:pointer"
                              onmouseover="this.style.background='#fef2f2'" onmouseout="this.style.background='white'">
                        Archive
                      </button>
                    </form>
                    <?php endif; ?>
                    <form method="POST" style="margin:0">
                      <input type="hidden" name="delete_appointment" value="1">
                      <input type="hidden" name="appt_id" value="<?= $b['id'] ?>">
                      <input type="hidden" name="view" value="<?= clean($view) ?>">
                      <input type="hidden" name="location" value="<?= clean($location) ?>">
                      <input type="hidden" name="course" value="<?= clean($courseFilter) ?>">
                      <input type="hidden" name="status_filter" value="<?= clean($statusFilter) ?>">
                      <input type="hidden" name="from" value="<?= clean($from) ?>">
                      <input type="hidden" name="to" value="<?= clean($to) ?>">
                      <button type="submit" onclick="return confirm('Permanently delete this booking? This cannot be undone.')"
                              style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;
                                     font-size:13px;color:#b91c1c;background:white;border:0;text-align:left;cursor:pointer"
                              onmouseover="this.style.background='#fef2f2'" onmouseout="this.style.background='white'">
                        Delete
                      </button>
                    </form>
                    <?php endif; ?>
                  </div>
                </div>
              </td>

            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php endforeach; ?>
  <?php endif; ?>

</div><!-- .card -->

<!-- SMS notification modal -->
<div id="sms-modal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1010;align-items:center;justify-content:center">
  <div style="background:white;border-radius:14px;width:460px;max-width:94vw;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="padding:18px 22px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between">
      <div style="display:flex;align-items:center;gap:8px">
        <span style="font-size:18px">💬</span>
        <div id="sms-modal-title" style="font-size:15px;font-weight:700;color:var(--navy)">SMS Already Sent</div>
      </div>
      <button type="button" onclick="closeSmsModal()" style="background:none;border:none;font-size:22px;color:var(--muted);cursor:pointer;line-height:1;padding:0 4px">×</button>
    </div>
    <div id="sms-modal-body" style="padding:18px 22px;max-height:50vh;overflow-y:auto"></div>
    <div id="sms-modal-footer" style="padding:14px 22px;border-top:1px solid var(--border);display:flex;gap:8px;justify-content:flex-end"></div>
  </div>
</div>

<!-- Email notification modal (multi-step) -->
<div id="email-modal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1000;align-items:center;justify-content:center">
  <div style="background:white;border-radius:14px;width:480px;max-width:94vw;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <!-- Header -->
    <div style="padding:18px 22px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
      <div id="email-modal-title" style="font-size:15px;font-weight:700;color:var(--navy)">Email Notification</div>
      <button type="button" onclick="closeEmailModal()" style="background:none;border:none;font-size:22px;color:var(--muted);cursor:pointer;line-height:1;padding:0 4px">×</button>
    </div>
    <!-- Body -->
    <div id="email-modal-body" style="padding:18px 22px;max-height:50vh;overflow-y:auto">
    </div>
    <!-- Footer -->
    <div id="email-modal-footer" style="padding:14px 22px;border-top:1px solid var(--border);display:flex;gap:8px;justify-content:flex-end">
    </div>
  </div>
</div>

<script>
// ── Email + SMS notification modal state ──────────────────────────────────
var _emState  = { apptId: 0, status: '', existingPending: [], matchingRules: [] };
var _smsState = { apptId: 0, status: '', existingPending: [], matchingRules: [] };

function closeEmailModal() {
    document.getElementById('email-modal').style.display = 'none';
    // After email modal is dismissed, show SMS modal if there's history to prompt about
    checkShowSmsModal();
}

function escH(s) {
    var d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
}

// ── Step 1: Handle existing pending emails ──────────────────────────────
function showPendingStep() {
    var titleEl  = document.getElementById('email-modal-title');
    var bodyEl   = document.getElementById('email-modal-body');
    var footerEl = document.getElementById('email-modal-footer');
    var pending  = _emState.existingPending;

    titleEl.textContent = 'Existing Scheduled Emails';
    var html = '<p style="font-size:13px;color:var(--slate);margin:0 0 12px">This booking has <strong>' +
               pending.length + '</strong> email(s) already scheduled from a previous status change:</p>';
    html += '<div style="display:flex;flex-direction:column;gap:8px;margin-bottom:8px">';
    pending.forEach(function(p) {
        html += '<div style="border:1px solid var(--border);border-radius:8px;padding:10px 14px;font-size:12px">' +
                  '<div style="font-weight:600;color:var(--navy)">' + escH(p.template_title) + '</div>' +
                  (p.rule_name ? '<div style="color:var(--muted);margin-top:2px">' + escH(p.rule_name) + '</div>' : '') +
                  (p.triggered_status ? '<div style="margin-top:4px"><span style="display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;background:#fef3c730;color:#d97706;border:1px solid #fde68a;font-weight:600">Status: ' + escH(p.triggered_status) + '</span></div>' : '') +
                  (p.scheduled_at ? '<div style="color:var(--muted);font-size:11px;margin-top:4px">Scheduled: ' + escH(p.scheduled_at) + '</div>' : '') +
                '</div>';
    });
    html += '</div>';
    bodyEl.innerHTML = html;

    footerEl.innerHTML =
        '<button type="button" class="btn btn-danger btn-sm" onclick="cancelOldAndContinue()" style="margin-right:auto">Cancel Previous & Continue</button>' +
        '<button type="button" class="btn btn-secondary btn-sm" onclick="keepOldAndContinue()">Keep Previous & Continue</button>';

    document.getElementById('email-modal').style.display = 'flex';
}

function cancelOldAndContinue() {
    var ids = _emState.existingPending.map(function(p) { return p.id; });
    fetch('appointments.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'cancel_pending=1&ajax=1&queue_ids=' + encodeURIComponent(JSON.stringify(ids))
    })
    .then(function(r) { return r.json(); })
    .then(function() { showNewRuleStep(); })
    .catch(function() { showNewRuleStep(); });
}

function keepOldAndContinue() {
    showNewRuleStep();
}

// ── Step 2: Ask about new notification ──────────────────────────────────
function showNewRuleStep() {
    var titleEl  = document.getElementById('email-modal-title');
    var bodyEl   = document.getElementById('email-modal-body');
    var footerEl = document.getElementById('email-modal-footer');
    var rules    = _emState.matchingRules;

    if (!rules || rules.length === 0) {
        // No matching rules for the new status — just close
        closeEmailModal();
        return;
    }

    titleEl.textContent = 'Send Email Notification?';
    var html = '<p style="font-size:13px;color:var(--slate);margin:0 0 12px">' +
               'The following email rule(s) match the new status <strong>' +
               escH(_emState.status.replace('-',' ')) + '</strong>:</p>';
    html += '<div style="display:flex;flex-direction:column;gap:8px;margin-bottom:8px">';
    rules.forEach(function(r) {
        html += '<div style="border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;font-size:12px;background:#f0fdf4">' +
                  '<div style="font-weight:600;color:#166534">' + escH(r.template_title) + '</div>' +
                  '<div style="color:#15803d;margin-top:2px">' + escH(r.rule_name) + '</div>' +
                '</div>';
    });
    html += '</div>';
    bodyEl.innerHTML = html;

    footerEl.innerHTML =
        '<button type="button" class="btn btn-secondary btn-sm" onclick="closeEmailModal()">Do Not Send</button>' +
        '<button type="button" class="btn btn-primary btn-sm" id="confirm-send-btn" onclick="confirmSendNew()">Send Notification</button>';

    document.getElementById('email-modal').style.display = 'flex';
}

function confirmSendNew() {
    var btn = document.getElementById('confirm-send-btn');
    if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }

    fetch('appointments.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'confirm_email_send=1&ajax=1&appt_id=' + _emState.apptId +
              '&status=' + encodeURIComponent(_emState.status)
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
        document.getElementById('email-modal').style.display = 'none';
        if (d.queued > 0) {
            var indicator = document.querySelector('.save-indicator-' + _emState.apptId);
            if (indicator) {
                indicator.textContent = '✓ ' + d.queued + ' email(s) queued';
                indicator.style.display = 'block';
                setTimeout(function() { indicator.style.display = 'none'; indicator.textContent = '✓ Saved'; }, 3000);
            }
        }
        // Show SMS modal after email is resolved
        checkShowSmsModal();
    })
    .catch(function() {
        document.getElementById('email-modal').style.display = 'none';
        checkShowSmsModal();
    });
}

// ── SMS modal functions (parallel to email modal: two-step pending→rules) ─
function checkShowSmsModal() {
    var hasPending = _smsState.existingPending.length > 0;
    var hasRules   = _smsState.matchingRules.length > 0;
    if (!hasPending && !hasRules) return;
    if (hasPending) {
        showSmsPendingStep();
    } else {
        showSmsRulesStep();
    }
}

function closeSmsModal() {
    document.getElementById('sms-modal').style.display = 'none';
    _smsState.matchingRules   = [];
    _smsState.existingPending = [];
}

function showSmsPendingStep() {
    var titleEl  = document.getElementById('sms-modal-title');
    var bodyEl   = document.getElementById('sms-modal-body');
    var footerEl = document.getElementById('sms-modal-footer');
    var pending  = _smsState.existingPending;

    titleEl.textContent = 'Existing Scheduled SMS';
    var html = '<p style="font-size:13px;color:var(--slate);margin:0 0 12px">This booking has <strong>' +
               pending.length + '</strong> SMS already scheduled from a previous status change:</p>';
    html += '<div style="display:flex;flex-direction:column;gap:8px;margin-bottom:8px">';
    pending.forEach(function(p) {
        html += '<div style="border:1px solid var(--border);border-radius:8px;padding:10px 14px;font-size:12px">' +
                  '<div style="font-weight:600;color:var(--navy)">' + escH(p.template_name) + '</div>' +
                  (p.rule_name ? '<div style="color:var(--muted);margin-top:2px">' + escH(p.rule_name) + '</div>' : '') +
                  (p.triggered_status ? '<div style="margin-top:4px"><span style="display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;background:#fef3c730;color:#d97706;border:1px solid #fde68a;font-weight:600">Status: ' + escH(p.triggered_status) + '</span></div>' : '') +
                  (p.scheduled_at ? '<div style="color:var(--muted);font-size:11px;margin-top:4px">Scheduled: ' + escH(p.scheduled_at) + '</div>' : '') +
                '</div>';
    });
    html += '</div>';
    bodyEl.innerHTML = html;

    footerEl.innerHTML =
        '<button type="button" class="btn btn-danger btn-sm" onclick="smsCancelOldAndContinue()" style="margin-right:auto">Cancel Previous & Continue</button>' +
        '<button type="button" class="btn btn-secondary btn-sm" onclick="smsKeepOldAndContinue()">Keep Previous & Continue</button>';

    document.getElementById('sms-modal').style.display = 'flex';
}

function smsCancelOldAndContinue() {
    var ids = _smsState.existingPending.map(function(p) { return p.id; });
    fetch('appointments.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'cancel_pending_sms=1&ajax=1&queue_ids=' + encodeURIComponent(JSON.stringify(ids))
    })
    .then(function(r) { return r.json(); })
    .then(function() { showSmsRulesStep(); })
    .catch(function() { showSmsRulesStep(); });
}

function smsKeepOldAndContinue() {
    showSmsRulesStep();
}

function showSmsRulesStep() {
    var titleEl  = document.getElementById('sms-modal-title');
    var bodyEl   = document.getElementById('sms-modal-body');
    var footerEl = document.getElementById('sms-modal-footer');
    var rules    = _smsState.matchingRules;

    if (!rules || rules.length === 0) {
        closeSmsModal();
        return;
    }

    titleEl.textContent = 'Send SMS Notification?';
    var html = '<p style="font-size:13px;color:var(--slate);margin:0 0 12px">' +
               'The following SMS rule(s) match the new status <strong>' +
               escH(_smsState.status.replace('-',' ')) + '</strong>:</p>';
    html += '<div style="display:flex;flex-direction:column;gap:8px;margin-bottom:8px">';
    rules.forEach(function(r) {
        html += '<div style="border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;font-size:12px;background:#f0fdf4">' +
                  '<div style="font-weight:600;color:#166534">' + escH(r.template_name) + '</div>' +
                  '<div style="color:#15803d;margin-top:2px">' + escH(r.rule_name) + '</div>' +
                '</div>';
    });
    html += '</div>';
    bodyEl.innerHTML = html;

    footerEl.innerHTML =
        '<button type="button" class="btn btn-secondary btn-sm" onclick="closeSmsModal()">Do Not Send</button>' +
        '<button type="button" class="btn btn-primary btn-sm" id="sms-confirm-btn" onclick="confirmSendSms()">Send Notification</button>';

    document.getElementById('sms-modal').style.display = 'flex';
}

function confirmSendSms() {
    var btn = document.getElementById('sms-confirm-btn');
    if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }
    fetch('appointments.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'confirm_sms_send=1&ajax=1&appt_id=' + _smsState.apptId + '&status=' + encodeURIComponent(_smsState.status)
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
        closeSmsModal();
        if (d.queued > 0) {
            var indicator = document.querySelector('.save-indicator-' + _smsState.apptId);
            if (indicator) {
                indicator.textContent = '✓ ' + d.queued + ' SMS queued';
                indicator.style.display = 'block';
                setTimeout(function() { indicator.style.display = 'none'; indicator.textContent = '✓ Saved'; }, 3000);
            }
        }
    })
    .catch(function() { closeSmsModal(); });
}

// ── Main flow: status change handler ────────────────────────────────────
function handleStatusChangeResult(apptId, newStatus, data) {
    if (!data.status_changed) return; // no change → nothing to do

    // Capture email state
    _emState.apptId          = apptId;
    _emState.status          = newStatus;
    _emState.existingPending = data.existing_pending    || [];
    _emState.matchingRules   = data.matching_rules      || [];

    // Capture SMS state
    _smsState.apptId          = apptId;
    _smsState.status          = newStatus;
    _smsState.matchingRules   = data.sms_matching_rules   || [];
    _smsState.existingPending = data.sms_existing_pending || [];

    var hasEmail = _emState.matchingRules.length > 0 || _emState.existingPending.length > 0;

    if (hasEmail) {
        // Show email modal first; SMS modal chains after it closes
        if (_emState.existingPending.length > 0) {
            showPendingStep();
        } else {
            showNewRuleStep();
        }
    } else {
        // No email to show — go straight to SMS modal if needed
        checkShowSmsModal();
    }
}

// Actions dropdown toggle
function toggleActionsMenu(btn) {
    var wrap = btn.closest('.crm-actions-wrap');
    var menu = wrap.querySelector('.crm-actions-menu');
    var isOpen = menu.style.display === 'block';
    document.querySelectorAll('.crm-actions-menu').forEach(function(m) { m.style.display = 'none'; });
    if (!isOpen) menu.style.display = 'block';
}
document.addEventListener('click', function(e) {
    if (!e.target.closest('.crm-actions-wrap')) {
        document.querySelectorAll('.crm-actions-menu').forEach(function(m) { m.style.display = 'none'; });
    }
});

// Auto-save attendance status on change
document.querySelectorAll('.attendance-select').forEach(function(sel) {
    sel.addEventListener('change', function() {
        var id        = this.dataset.id;
        var newStatus = this.value;
        var indicator = document.querySelector('.save-indicator-' + id);
        var colors    = {
            'pending':   ['#f59e0b', '#fff8e1'],
            'paid':      ['#3b82f6', '#eff6ff'],
            'confirmed': ['#0d9488', '#f0fdfa'],
            'attended':  ['#10b981', '#f0fdf4'],
            'no-show':   ['#ef4444', '#fef2f2'],
            'cancelled': ['#94a3b8', '#f8fafc'],
            'refunded':  ['#8b5cf6', '#faf5ff'],
        };
        var c = colors[newStatus] || ['#6b7280', '#f8fafc'];
        this.style.borderColor = c[0];
        this.style.background  = c[0] + '18';
        this.style.color       = c[0];

        fetch('appointments.php', {
            method:  'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body:    'update_attendance=1&ajax=1&appt_id=' + id + '&status=' + encodeURIComponent(newStatus)
        })
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (d.success && indicator) {
                indicator.style.display = 'block';
                setTimeout(function() { indicator.style.display = 'none'; }, 2000);
            }
            // Show email notification prompt if applicable
            handleStatusChangeResult(id, newStatus, d);
        })
        .catch(function() {
            // Silent fail — status still visually updated
        });
    });
});
</script>

<?php renderFooter(); ?>

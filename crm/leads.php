<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

// Fallback in case the deployed config.php predates the helper
if (!function_exists('getOrderLeadStatuses')) {
    function getOrderLeadStatuses(): array {
        return [
            'pending'  => 'Pending',
            'failed'   => 'Failed',
            'enrolled' => 'Enrolled',
            'refunded' => 'Refunded',
            'closed'   => 'Closed',
        ];
    }
}

$db = getDB();
$_currentUser = currentUser();

// Check if archived column exists on appointments
$apptHasArchived = false;
try {
    $col = $db->query("SHOW COLUMNS FROM appointments LIKE 'archived'");
    $apptHasArchived = ($col && $col->rowCount() > 0);
} catch (Exception $e) {}

// Handle archive / unarchive / delete actions
if ($_SERVER['REQUEST_METHOD'] === 'POST'
  && ($_currentUser['role'] ?? '') === 'admin'
  && (isset($_POST['archive_lead']) || isset($_POST['unarchive_lead']) || isset($_POST['delete_lead']))) {
  $leadId = (int)($_POST['lead_id'] ?? 0);
  if ($leadId) {
    if (isset($_POST['delete_lead'])) {
      logActivity($leadId, null, 'Lead Deleted', 'Lead permanently deleted by ' . (currentUser()['full_name'] ?? 'staff'));
      try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$leadId]); } catch (Exception $e) {}
      $db->prepare("DELETE FROM appointments WHERE lead_id=?")->execute([$leadId]);
      $db->prepare("DELETE FROM leads WHERE id=?")->execute([$leadId]);
      setFlash('success', 'Lead and all related bookings deleted.');
    } else {
      $archived = isset($_POST['archive_lead']) ? 1 : 0;
      $db->prepare("UPDATE leads SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $leadId]);
      if ($apptHasArchived) {
          $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE lead_id=?")->execute([$archived, $leadId]);
      }
      if ($archived) {
          try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$leadId]); } catch (Exception $e) {}
      }
      logActivity(
        $leadId,
        null,
        $archived ? 'Lead Archived' : 'Lead Unarchived',
        ($archived ? 'Lead archived by ' : 'Lead unarchived by ') . (currentUser()['full_name'] ?? 'staff')
      );
      setFlash('success', $archived ? 'Lead and bookings archived.' : 'Lead and bookings unarchived.');
    }
  }
  header('Location: leads.php' . (!empty($_POST['archived_view']) ? '?archived=1' : ''));
  exit;
}

// Safely check if woo_order_status column exists
$hasWooStatus = false;
try {
  $col = $db->query("SHOW COLUMNS FROM appointments LIKE 'woo_order_status'");
  $hasWooStatus = ($col->rowCount() > 0);
} catch (Exception $e) {
  $hasWooStatus = false;
}

$search = trim($_GET['search'] ?? '');
$status = $_GET['status'] ?? '';
$woo_status = $_GET['woo_status'] ?? '';
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to'] ?? '');
$dupeOnly = !empty($_GET['dupes']);
$archivedView = !empty($_GET['archived']);
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

// Sorting
$allowed_sorts = [
  'order_id' => 'CAST(COALESCE(a.woo_order_id, l.submission_id) AS UNSIGNED)',
  'name' => 'l.first_name',
  'lead_type' => "CASE WHEN a.woo_order_id IS NOT NULL THEN 1 WHEN l.source LIKE 'Elementor Form:%' THEN 2 ELSE 3 END",
  'lead_date' => 'COALESCE(l.lead_date, l.created_at)',
  'lead_status' => 'l.status',
  'order_status' => 'COALESCE(a.woo_order_status, \'\')',
];
$sort = isset($_GET['sort']) && array_key_exists($_GET['sort'], $allowed_sorts) ? $_GET['sort'] : 'order_id';
$dir = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
$orderSQL = $allowed_sorts[$sort] . ' ' . $dir;

$where = [$archivedView ? 'l.archived = 1' : 'l.archived = 0', "NOT (l.source LIKE 'Elementor Form:%' AND l.status != 'enrolled')"];
$params = [];

if ($search) {
  $where[] = "(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR l.postcode LIKE ? OR l.city LIKE ?)";
  $s = "%$search%";
  array_push($params, $s, $s, $s, $s, $s, $s);
}
if ($status) {
  $where[] = "l.status = ?";
  $params[] = $status;
}
if ($woo_status && $hasWooStatus) {
  $where[] = "a.woo_order_status = ?";
  $params[] = $woo_status;
}
if ($dateFrom) {
  $where[] = "COALESCE(l.lead_date, l.created_at) >= ?";
  $params[] = $dateFrom . ' 00:00:00';
}
if ($dateTo) {
  $where[] = "COALESCE(l.lead_date, l.created_at) <= ?";
  $params[] = $dateTo . ' 23:59:59';
}
if ($dupeOnly) {
  $where[] = "(
        LOWER(l.email) IN (SELECT LOWER(email) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1)
        OR (l.phone IS NOT NULL AND TRIM(l.phone) != '' AND TRIM(l.phone) IN (SELECT TRIM(phone) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1))
        OR CONCAT(LOWER(TRIM(l.first_name)),' ',LOWER(TRIM(l.last_name))) IN (SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1)
    )";
}

$whereSQL = implode(' AND ', $where);

$countSQL = "SELECT COUNT(*) FROM leads l LEFT JOIN appointments a ON a.id = (SELECT MAX(id) FROM appointments WHERE lead_id = l.id AND woo_order_id IS NOT NULL AND woo_order_id != '') WHERE $whereSQL";
$countStmt = $db->prepare($countSQL);
$countStmt->execute($params);
$totalCount = (int) $countStmt->fetchColumn();
$totalPages = max(1, ceil($totalCount / $perPage));

$wooStatusSelect = $hasWooStatus ? "a.woo_order_status," : "NULL AS woo_order_status,";

$stmt = $db->prepare("
    SELECT l.*, a.woo_order_id, $wooStatusSelect a.amount_paid, a.status AS appt_status,
           b.id AS booking_id, b.appointment_date AS booking_date
    FROM leads l
    LEFT JOIN appointments a ON a.id = (SELECT MAX(id) FROM appointments WHERE lead_id = l.id AND woo_order_id IS NOT NULL AND woo_order_id != '')
    LEFT JOIN appointments b ON b.id = (SELECT MAX(id) FROM appointments WHERE lead_id = l.id)
    WHERE $whereSQL
    ORDER BY $orderSQL
    LIMIT $perPage OFFSET $offset
");
$stmt->execute($params);
$leads = $stmt->fetchAll();

// ── Duplicate detection (Order Leads only — email, phone, name) ──────────
$_odBase = "archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled')";
$dupOrderEmails = $db->query("SELECT LOWER(email), COUNT(*) FROM leads WHERE $_odBase AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
$dupOrderPhones = $db->query("SELECT TRIM(phone), COUNT(*) FROM leads WHERE $_odBase AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
$dupOrderNames = $db->query("SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))), COUNT(*) FROM leads WHERE $_odBase GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
$dupeTotalCount = (int) $db->query("SELECT COUNT(*) FROM leads l WHERE l.archived=0 AND NOT (l.source LIKE 'Elementor Form:%' AND l.status != 'enrolled') AND (LOWER(l.email) IN (SELECT LOWER(email) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1) OR (l.phone IS NOT NULL AND TRIM(l.phone) != '' AND TRIM(l.phone) IN (SELECT TRIM(phone) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1)) OR CONCAT(LOWER(TRIM(l.first_name)),' ',LOWER(TRIM(l.last_name))) IN (SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1))")->fetchColumn();

function leadDuplicateBadge(array $lead, array $dupEmails, array $dupPhones, array $dupNames): string
{
  $reasons = [];
  $email = strtolower(trim($lead['email'] ?? ''));
  if ($email !== '' && isset($dupEmails[$email]))
    $reasons[] = 'Email ×' . $dupEmails[$email];
  $phone = trim($lead['phone'] ?? '');
  if ($phone !== '' && isset($dupPhones[$phone]))
    $reasons[] = 'Phone ×' . $dupPhones[$phone];
  $name = strtolower(trim($lead['first_name'] ?? '') . ' ' . trim($lead['last_name'] ?? ''));
  if (isset($dupNames[$name]))
    $reasons[] = 'Name ×' . $dupNames[$name];
  if (empty($reasons))
    return '';
  $tip = htmlspecialchars(implode(', ', $reasons));
  return '<div style="margin-top:3px"><span title="' . $tip . '" style="display:inline-flex;align-items:center;gap:3px;font-size:10px;font-weight:700;color:#ef4444;background:#fef2f2;border:1px solid #fecaca;padding:1px 8px;border-radius:4px;letter-spacing:0.04em;cursor:default">⚠ ' . implode(' · ', $reasons) . '</span></div>';
}

function leadTypeBadge(array $lead): string
{
  if (!empty($lead['woo_order_id'])) {
    return '<span style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;background:#eff6ff;color:#3b82f6;border:1px solid #bfdbfe;white-space:nowrap">WooOrder</span>';
  }
  if (!empty($lead['source']) && strpos($lead['source'], 'Elementor Form:') === 0) {
    return '<span style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;background:#fdf4ff;color:#d53f8c;border:1px solid #f0abfc;white-space:nowrap">Form</span>';
  }
  return '<span style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;background:#f8fafc;color:#64748b;border:1px solid #e2e8f0;white-space:nowrap">Manual Entry</span>';
}

function wooStatusBadge(?string $status): string
{
  if (!$status)
    return '<span style="color:var(--muted-light)">—</span>';
  $map = [
    'processing' => ['#3b82f6', 'Processing'],
    'completed' => ['#10b981', 'Completed'],
    'cancelled' => ['#ef4444', 'Cancelled'],
    'refunded' => ['#8b5cf6', 'Refunded'],
    'failed' => ['#f97316', 'Failed'],
    'on-hold' => ['#f59e0b', 'On Hold'],
    'pending' => ['#94a3b8', 'Pending']
  ];
  [$color, $label] = $map[strtolower($status)] ?? ['#94a3b8', ucfirst($status)];
  return '<span class="badge" style="background:' . $color . '15;color:' . $color . ';border:1px solid ' . $color . '30">' . $label . '</span>';
}

function leadStatusBadge(string $status): string
{
  $map = [
    'pending'  => ['#f59e0b', 'Pending'],
    'failed'   => ['#ef4444', 'Failed'],
    'enrolled' => ['#10b981', 'Enrolled'],
    'refunded' => ['#8b5cf6', 'Refunded'],
    'closed'   => ['#6b7280', 'Closed'],
  ];
  [$color, $label] = $map[$status] ?? ['#94a3b8', ucfirst($status)];
  return '<span class="badge" style="background:' . $color . '15;color:' . $color . ';border:1px solid ' . $color . '30">' . $label . '</span>';
}

function orderSubIdDisplay(array $lead): string
{
  if (!empty($lead['woo_order_id'])) {
    return '<span style="font-size:12px;color:#3b82f6;font-weight:600">#' . (int) $lead['woo_order_id'] . '</span>';
  }
  if (!empty($lead['submission_id'])) {
    return '<span style="font-size:12px;color:#d53f8c;font-weight:600">#' . htmlspecialchars($lead['submission_id']) . '</span>';
  }
  return '<span style="color:var(--muted)">—</span>';
}

function sourceDisplay(string $source): string
{
  return htmlspecialchars(preg_replace('/^Elementor Form:\s*/i', '', $source));
}

function sortLink(string $col, string $label, string $currentSort, string $currentDir, array $extra = []): string
{
  $newDir = ($currentSort === $col && $currentDir === 'DESC') ? 'ASC' : 'DESC';
  $icon = '';
  if ($currentSort === $col) {
    $icon = ' <span style="font-size:10px;opacity:0.7">' . ($currentDir === 'DESC' ? '▼' : '▲') . '</span>';
  }
  $qs = http_build_query(array_merge($extra, ['sort' => $col, 'dir' => $newDir]));
  return '<a href="?' . $qs . '" style="color:inherit;text-decoration:none;white-space:nowrap;display:inline-flex;align-items:center;gap:3px">' . $label . $icon . '</a>';
}

$exportQS = http_build_query(array_filter([
  'type'       => 'order_leads',
  'search'     => $search,
  'status'     => $status,
  'woo_status' => $woo_status,
  'date_from'  => $dateFrom,
  'date_to'    => $dateTo,
  'dupes'      => $dupeOnly ? '1' : '',
  'archived'   => $archivedView ? '1' : '',
], 'strlen'));
renderHeader('Leads', 'leads');
?>

<div class="card">
  <div class="card-header">
    <span class="card-title">All Leads <span
        style="font-size:13px;color:var(--muted);font-weight:400">(<?= $totalCount ?>)</span></span>
    <div style="display:flex;gap:8px">
      <a href="export.php?<?= clean($exportQS) ?>" class="btn btn-secondary btn-sm" title="Download filtered list as CSV">⬇ Export CSV</a>
      <a href="lead_add.php" class="btn btn-primary btn-sm">+ Add New Lead</a>
    </div>
  </div>

  <!-- Filters -->
  <form method="GET">
    <div class="filter-row" style="align-items:center">
      <input type="text" name="search" value="<?= clean($search) ?>"
        placeholder="Search name, email, phone, location..." class="filter-input" style="max-width:280px">
      <select name="status" class="filter-select" style="width:150px">
        <option value="">All Statuses</option>
        <?php foreach (getOrderLeadStatuses() as $val => $label): ?>
          <option value="<?= $val ?>" <?= $status === $val ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
      <?php if ($hasWooStatus): ?>
        <select name="woo_status" class="filter-select" style="width:160px">
          <option value="">All WC Statuses</option>
          <?php foreach (['processing' => 'Processing', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'refunded' => 'Refunded', 'failed' => 'Failed', 'pending' => 'Pending'] as $v => $l): ?>
            <option value="<?= $v ?>" <?= $woo_status === $v ? 'selected' : '' ?>><?= $l ?></option>
          <?php endforeach; ?>
        </select>
      <?php endif; ?>
      <input type="date" name="date_from" value="<?= clean($dateFrom) ?>" class="filter-input" style="width:145px" title="Lead date from">
      <input type="date" name="date_to" value="<?= clean($dateTo) ?>" class="filter-input" style="width:145px" title="Lead date to">
      <input type="hidden" name="dupes" value="<?= $dupeOnly ? '1' : '' ?>" id="leads-dupes-input">
      <?php if ($archivedView): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
      <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
      <?php if ($search || $status || $woo_status || $dateFrom || $dateTo || $dupeOnly || $archivedView): ?>
        <a href="leads.php" class="btn btn-secondary btn-sm">✕ Clear</a>
      <?php endif; ?>
      <?php if ($dupeOnly): ?>
        <button type="button" onclick="document.getElementById('leads-dupes-input').value='';this.form.submit()"
          class="btn btn-sm" style="background:#fef2f2;color:#ef4444;border:1px solid #fecaca;white-space:nowrap">
          ⚠ Duplicates (<?= $dupeTotalCount ?>) ✕
        </button>
      <?php else: ?>
        <button type="button" onclick="document.getElementById('leads-dupes-input').value='1';this.form.submit()"
          class="btn btn-secondary btn-sm" style="white-space:nowrap">
          ⚠ Duplicates<?php if ($dupeTotalCount > 0): ?> <span
              style="display:inline-block;background:#ef4444;color:#fff;font-size:10px;font-weight:700;padding:0 6px;border-radius:10px;line-height:1.7;margin-left:2px"><?= $dupeTotalCount ?></span><?php endif; ?>
        </button>
      <?php endif; ?>
      <span style="margin-left:auto;font-size:12px;color:var(--muted)">
        <?php if ($archivedView): ?>
          <a href="leads.php" style="color:var(--muted);text-decoration:none">View Active</a>
        <?php else: ?>
          <a href="leads.php?archived=1" style="color:var(--muted);text-decoration:none">View Archived</a>
        <?php endif; ?>
      </span>
    </div>
  </form>

  <?php if ($leads): ?>
    <div class="table-wrap">
      <table>
        <?php
        $qBase = array_filter(['search' => $search, 'status' => $status, 'woo_status' => $woo_status, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'dupes' => $dupeOnly ? '1' : null, 'archived' => $archivedView ? '1' : null, 'page' => $page > 1 ? $page : null]);
        ?>
        <thead>
          <tr>
            <th><?= sortLink('order_id', 'Order / Sub ID', $sort, $dir, $qBase) ?></th>
            <th><?= sortLink('name', 'Name', $sort, $dir, $qBase) ?></th>
            <th>Preferred Name</th>
            <th>Email Address</th>
            <th>Contact Number</th>
            <th>Source</th>
            <th><?= sortLink('lead_date', 'Lead Date', $sort, $dir, $qBase) ?></th>
            <th><?= sortLink('order_status', 'Order Status', $sort, $dir, $qBase) ?></th>
            <th><?= sortLink('lead_status', 'Lead Status', $sort, $dir, $qBase) ?></th>
            <th style="width:100px">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($leads as $lead):
            $leadDateTs = strtotime($lead['lead_date'] ?: $lead['created_at']);
            $isNewLead = (time() - $leadDateTs) < 86400;
            ?>
            <tr>
              <td><?= orderSubIdDisplay($lead) ?></td>
              <td>
                <a href="lead_view.php?id=<?= $lead['id'] ?>"
                  style="font-weight:600;color:var(--teal);text-decoration:none;display:inline-flex;align-items:center;gap:6px">
                  <?= clean($lead['first_name'] . ' ' . $lead['last_name']) ?>
                  <?php if ($isNewLead): ?>
                    <span style="font-size:11px;font-weight:600;background:#dcfce7;color:#15803d;
                           padding:1px 7px;border-radius:20px;border:1px solid #bbf7d0;
                           white-space:nowrap">New</span>
                  <?php endif; ?>
                </a>
                <?= leadDuplicateBadge($lead, $dupOrderEmails, $dupOrderPhones, $dupOrderNames) ?>
              </td>
              <td style="font-size:13px;color:var(--muted)"><?= clean($lead['preferred_name'] ?? '') ?: '—' ?></td>
              <td style="font-size:13px"><?= clean($lead['email']) ?></td>
              <td style="font-size:13px"><?= clean($lead['phone'] ?: '—') ?></td>
              <td style="font-size:13px"><?= $lead['source'] ? sourceDisplay($lead['source']) : '—' ?></td>
              <td style="font-size:12px;color:var(--muted);white-space:nowrap">
                <?php
                  if ($lead['lead_date'] && $lead['created_at']) {
                      echo formatDate($lead['lead_date']) . ', ' . date('g:i A', strtotime($lead['created_at']));
                  } elseif ($lead['lead_date']) {
                      echo formatDate($lead['lead_date']);
                  } else {
                      echo formatDateTime($lead['created_at']);
                  }
                ?>
              </td>
              <td><?= wooStatusBadge($lead['woo_order_status'] ?? '') ?></td>
              <td><?= leadStatusBadge($lead['status'] ?? 'new') ?></td>
              <td>
                <div class="crm-actions-wrap" style="position:relative;display:inline-block">
                  <button class="crm-actions-toggle" style="display:inline-flex;align-items:center;gap:5px;padding:5px 10px;
                       border-radius:7px;background:var(--bg);border:1px solid var(--border);
                       color:var(--slate);cursor:pointer;font-size:12px;font-weight:600;
                       white-space:nowrap" onclick="toggleActionsMenu(this)">
                    Actions <span style="font-size:10px">▾</span>
                  </button>
                  <div class="crm-actions-menu" style="display:none;position:absolute;right:0;top:calc(100% + 4px);
                       min-width:160px;background:#fff;border:1px solid var(--border);
                       border-radius:10px;box-shadow:0 4px 16px rgba(0,0,0,.1);z-index:100;overflow:hidden">
                    <a href="lead_view.php?id=<?= $lead['id'] ?>" style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                          color:var(--slate);text-decoration:none;transition:background 0.1s"
                      onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background=''">
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                        <circle cx="12" cy="12" r="3" />
                      </svg> View
                    </a>
                    <a href="lead_edit.php?id=<?= $lead['id'] ?>" style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                          color:var(--slate);text-decoration:none;transition:background 0.1s"
                      onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background=''">
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7" />
                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z" />
                      </svg> Edit
                    </a>
                    <?php if ($lead['status'] === 'enrolled'): ?>
                      <?php if (!empty($lead['booking_id'])): ?>
                        <a href="appointment_view.php?id=<?= $lead['booking_id'] ?>" style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                          color:#3b82f6;text-decoration:none;transition:background 0.1s"
                          onmouseover="this.style.background='#eff6ff'" onmouseout="this.style.background=''">
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                            <line x1="16" y1="2" x2="16" y2="6" />
                            <line x1="8" y1="2" x2="8" y2="6" />
                            <line x1="3" y1="10" x2="21" y2="10" />
                          </svg>
                          View Booking (<?= date('d F, Y', strtotime($lead['booking_date'])) ?>)
                        </a>
                      <?php else: ?>
                        <a href="appointment_add.php?lead_id=<?= $lead['id'] ?>" style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                          color:#10b981;text-decoration:none;transition:background 0.1s"
                          onmouseover="this.style.background='#f0fdf4'" onmouseout="this.style.background=''">
                          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                            <line x1="16" y1="2" x2="16" y2="6" />
                            <line x1="8" y1="2" x2="8" y2="6" />
                            <line x1="3" y1="10" x2="21" y2="10" />
                          </svg> Book Course
                        </a>
                      <?php endif; ?>
                    <?php endif; ?>
                    <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
                      <div style="height:1px;background:var(--border);margin:2px 0"></div>
                      <form method="POST" style="margin:0">
                        <input type="hidden" name="lead_id" value="<?= $lead['id'] ?>">
                        <input type="hidden" name="archived_view" value="<?= $archivedView ? '1' : '' ?>">
                        <?php if ($archivedView): ?>
                          <button type="submit" name="unarchive_lead" value="1" onclick="return confirm('Unarchive this lead?')" style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;font-size:13px;color:#0d9488;background:white;border:0;text-align:left;cursor:pointer">
                            Restore
                          </button>
                        <?php else: ?>
                          <button type="submit" name="archive_lead" value="1" onclick="return confirm('Archive this lead and all its bookings?')" style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;font-size:13px;color:#ef4444;background:white;border:0;text-align:left;cursor:pointer">
                            Archive
                          </button>
                        <?php endif; ?>
                      </form>
                      <form method="POST" style="margin:0">
                        <input type="hidden" name="lead_id" value="<?= $lead['id'] ?>">
                        <input type="hidden" name="archived_view" value="<?= $archivedView ? '1' : '' ?>">
                        <button type="submit" name="delete_lead" value="1" onclick="return confirm('Permanently delete this lead AND all its bookings? This cannot be undone.')" style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;font-size:13px;color:#b91c1c;background:white;border:0;text-align:left;cursor:pointer">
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

    <?php if ($totalPages > 1): ?>
      <div class="pagination">
        <?php for ($i = 1; $i <= $totalPages; $i++):
          $pArgs = array_filter(['page' => $i, 'search' => $search, 'status' => $status, 'woo_status' => $woo_status, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'dupes' => $dupeOnly ? '1' : null, 'archived' => $archivedView ? '1' : null, 'sort' => $sort !== 'order_id' ? $sort : null, 'dir' => $dir !== 'DESC' ? $dir : null]);
          ?>
          <a href="?<?= http_build_query($pArgs) ?>" class="page-link <?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
        <?php endfor; ?>
      </div>
    <?php endif; ?>

  <?php else: ?>
    <div class="empty-state">
      <div class="icon">👥</div>
      <h3>No leads found</h3>
      <p><?= ($search || $status || $woo_status) ? 'Try adjusting your filters.' : 'Add your first lead to get started.' ?>
      </p>
      <br><a href="lead_add.php" class="btn btn-primary">+ Add New Lead</a>
    </div>
  <?php endif; ?>
</div>

<script>
  function toggleActionsMenu(btn) {
    var wrap = btn.closest('.crm-actions-wrap');
    var menu = wrap.querySelector('.crm-actions-menu');
    var isOpen = menu.style.display === 'block';
    // Close all open menus first
    document.querySelectorAll('.crm-actions-menu').forEach(function (m) { m.style.display = 'none'; });
    if (!isOpen) menu.style.display = 'block';
  }
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.crm-actions-wrap')) {
      document.querySelectorAll('.crm-actions-menu').forEach(function (m) { m.style.display = 'none'; });
    }
  });
</script>
<?php renderFooter(); ?>

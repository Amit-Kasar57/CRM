<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();

// Handle archive / unarchive / delete actions
if ($_SERVER['REQUEST_METHOD'] === 'POST'
  && ($_currentUser['role'] ?? '') === 'admin'
  && (isset($_POST['archive_lead']) || isset($_POST['unarchive_lead']) || isset($_POST['delete_lead']))) {
  $leadId = (int)($_POST['lead_id'] ?? 0);
  if ($leadId) {
    if (isset($_POST['delete_lead'])) {
      logActivity($leadId, null, 'Lead Deleted', 'Lead permanently deleted by ' . (currentUser()['full_name'] ?? 'staff'));
      $db->prepare("DELETE FROM leads WHERE id=?")->execute([$leadId]);
      setFlash('success', 'Lead deleted.');
    } else {
      $archived = isset($_POST['archive_lead']) ? 1 : 0;
      $db->prepare("UPDATE leads SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $leadId]);
      logActivity(
        $leadId,
        null,
        $archived ? 'Lead Archived' : 'Lead Unarchived',
        ($archived ? 'Lead archived by ' : 'Lead unarchived by ') . (currentUser()['full_name'] ?? 'staff')
      );
      setFlash('success', $archived ? 'Lead archived.' : 'Lead unarchived.');
    }
  }
  header('Location: form_leads.php' . (!empty($_POST['archived_view']) ? '?archived=1' : ''));
  exit;
}

$search = trim($_GET['search'] ?? '');
$status = $_GET['status'] ?? '';
$formName = $_GET['form_name'] ?? '';
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to'] ?? '');
$dupeOnly = !empty($_GET['dupes']);
$archivedView = !empty($_GET['archived']);
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

// Sorting
$allowed_sorts = [
  'submission_id' => 'l.submission_id',
  'name' => 'l.first_name',
  'form_name' => 'l.source',
  'lead_date' => 'COALESCE(l.lead_date, l.created_at)',
  'lead_status' => 'l.status',
];
$sort = isset($_GET['sort']) && array_key_exists($_GET['sort'], $allowed_sorts) ? $_GET['sort'] : 'submission_id';
$dir = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
$orderSQL = $allowed_sorts[$sort] . ' ' . $dir;

$where = [$archivedView ? "l.archived = 1" : "l.archived = 0", "l.source LIKE 'Elementor Form:%'", "l.status != 'enrolled'"];
$params = [];

if ($search) {
  $where[] = "(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ?)";
  $s = "%$search%";
  array_push($params, $s, $s, $s, $s);
}
if ($status) {
  $where[] = "l.status = ?";
  $params[] = $status;
}
if ($formName) {
  $where[] = "l.source = ?";
  $params[] = 'Elementor Form: ' . $formName;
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
        LOWER(l.email) IN (SELECT LOWER(email) FROM leads WHERE archived=0 AND source LIKE 'Elementor Form:%' AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1)
        OR (l.phone IS NOT NULL AND TRIM(l.phone) != '' AND TRIM(l.phone) IN (SELECT TRIM(phone) FROM leads WHERE archived=0 AND source LIKE 'Elementor Form:%' AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1))
        OR CONCAT(LOWER(TRIM(l.first_name)),' ',LOWER(TRIM(l.last_name))) IN (SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) FROM leads WHERE archived=0 AND source LIKE 'Elementor Form:%' GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1)
    )";
}

$whereSQL = implode(' AND ', $where);

// Stats
$stats = $db->query("
    SELECT
        COUNT(*) AS total,
        SUM(status='new') AS new_count,
        SUM(status='contacted') AS contacted_count,
        SUM(status='enrolled') AS enrolled_count
    FROM leads
    WHERE source LIKE 'Elementor Form:%' AND (archived IS NULL OR archived = 0)
")->fetch();

// Form name list for filter dropdown
$formNames = $db->query(
  "SELECT DISTINCT REPLACE(source, 'Elementor Form: ', '') AS form_name
     FROM leads WHERE source LIKE 'Elementor Form:%' AND (archived IS NULL OR archived = 0)
     ORDER BY form_name"
)->fetchAll(PDO::FETCH_COLUMN);

$countSQL = "SELECT COUNT(*) FROM leads l WHERE $whereSQL";
$countStmt = $db->prepare($countSQL);
$countStmt->execute($params);
$totalCount = (int) $countStmt->fetchColumn();
$totalPages = max(1, ceil($totalCount / $perPage));

$stmt = $db->prepare("
    SELECT l.*,
           b.id AS booking_id, b.appointment_date AS booking_date
    FROM leads l
    LEFT JOIN appointments b ON b.id = (SELECT MAX(id) FROM appointments WHERE lead_id = l.id)
    WHERE $whereSQL
    ORDER BY $orderSQL
    LIMIT $perPage OFFSET $offset
");
$stmt->execute($params);
$leads = $stmt->fetchAll();

// ── Duplicate detection (Form Leads only — email, phone, name) ────────────
$_fdBase = "archived=0 AND source LIKE 'Elementor Form:%'";
$dupFormEmails = $db->query("SELECT LOWER(email), COUNT(*) FROM leads WHERE $_fdBase AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
$dupFormPhones = $db->query("SELECT TRIM(phone), COUNT(*) FROM leads WHERE $_fdBase AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
$dupFormNames = $db->query("SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))), COUNT(*) FROM leads WHERE $_fdBase GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
$dupeTotalCount = (int) $db->query("SELECT COUNT(*) FROM leads l WHERE l.archived=0 AND l.source LIKE 'Elementor Form:%' AND (LOWER(l.email) IN (SELECT LOWER(email) FROM leads WHERE archived=0 AND source LIKE 'Elementor Form:%' AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1) OR (l.phone IS NOT NULL AND TRIM(l.phone) != '' AND TRIM(l.phone) IN (SELECT TRIM(phone) FROM leads WHERE archived=0 AND source LIKE 'Elementor Form:%' AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1)) OR CONCAT(LOWER(TRIM(l.first_name)),' ',LOWER(TRIM(l.last_name))) IN (SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) FROM leads WHERE archived=0 AND source LIKE 'Elementor Form:%' GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1))")->fetchColumn();

function fl_statusBadge(string $status): string
{
  $map = [
    'new' => ['#3b82f6', 'New'],
    'contacted' => ['#f59e0b', 'Contacted'],
    'enrolled' => ['#10b981', 'Enrolled'],
    'refunded' => ['#8b5cf6', 'Refunded'],
    'closed' => ['#ef4444', 'Closed'],
  ];
  [$color, $label] = $map[$status] ?? ['#94a3b8', ucfirst($status)];
  return '<span class="badge" style="background:' . $color . '15;color:' . $color . ';border:1px solid ' . $color . '30">' . $label . '</span>';
}

function fl_duplicateBadge(array $lead, array $dupEmails, array $dupPhones, array $dupNames): string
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

function fl_sortLink(string $col, string $label, string $currentSort, string $currentDir, array $extra = []): string
{
  $newDir = ($currentSort === $col && $currentDir === 'DESC') ? 'ASC' : 'DESC';
  $icon = '';
  if ($currentSort === $col) {
    $icon = ' <span style="font-size:10px;opacity:0.7">' . ($currentDir === 'DESC' ? '▼' : '▲') . '</span>';
  }
  $qs = http_build_query(array_merge($extra, ['sort' => $col, 'dir' => $newDir]));
  return '<a href="?' . $qs . '" style="color:inherit;text-decoration:none;white-space:nowrap;display:inline-flex;align-items:center;gap:3px">' . $label . $icon . '</a>';
}

renderHeader('Form Leads', 'form-leads');
?>

<!-- Stats Bar -->
<div class="stats-grid" style="margin-bottom:20px">
  <?php
  $statItems = [
    ['Total Form Leads', $stats['total'], '#3b82f6'],
    ['New', $stats['new_count'], '#10b981'],
    ['Contacted', $stats['contacted_count'], '#f59e0b'],
    ['Enrolled', $stats['enrolled_count'], '#8b5cf6'],
    ['Duplicates', $dupeTotalCount, '#ef4444'],
  ];
  foreach ($statItems as [$label, $value, $color]):
    ?>
    <div class="card" style="padding:16px 20px;margin:0">
      <div
        style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:var(--muted);margin-bottom:6px">
        <?= $label ?></div>
      <div style="font-size:26px;font-weight:700;color:<?= $color ?>"><?= (int) $value ?></div>
    </div>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-header">
    <span class="card-title">Form Leads <span
        style="font-size:13px;color:var(--muted);font-weight:400">(<?= $totalCount ?>)</span></span>
    <?php
      $exportQS = http_build_query(array_filter([
        'type'      => 'form_leads',
        'search'    => $search,
        'status'    => $status,
        'form_name' => $formName,
        'date_from' => $dateFrom,
        'date_to'   => $dateTo,
        'dupes'     => $dupeOnly ? '1' : '',
        'archived'  => $archivedView ? '1' : '',
      ], 'strlen'));
    ?>
    <div style="display:flex;gap:8px">
      <a href="export.php?<?= clean($exportQS) ?>" class="btn btn-secondary btn-sm" title="Download filtered list as CSV">⬇ Export CSV</a>
      <a href="lead_add.php" class="btn btn-primary btn-sm">+ Add Lead</a>
    </div>
  </div>

  <!-- Filters -->
  <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;align-items:center">
    <input type="text" name="search" value="<?= clean($search) ?>" placeholder="Search name, email, phone..."
      style="max-width:240px">
    <select name="status" style="width:auto">
      <option value="">All Statuses</option>
      <?php foreach (getLeadStatuses() as $val => $lbl): ?>
        <option value="<?= $val ?>" <?= $status === $val ? 'selected' : '' ?>><?= $lbl ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($formNames): ?>
      <select name="form_name" style="width:auto">
        <option value="">All Forms</option>
        <?php foreach ($formNames as $fn): ?>
          <option value="<?= clean($fn) ?>" <?= $formName === $fn ? 'selected' : '' ?>><?= clean($fn) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <input type="date" name="date_from" value="<?= clean($dateFrom) ?>" style="width:145px" title="Lead date from">
    <input type="date" name="date_to" value="<?= clean($dateTo) ?>" style="width:145px" title="Lead date to">
    <input type="hidden" name="dupes" value="<?= $dupeOnly ? '1' : '' ?>" id="fl-dupes-input">
    <?php if ($archivedView): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
    <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
    <?php if ($search || $status || $formName || $dateFrom || $dateTo || $dupeOnly || $archivedView): ?>
      <a href="form_leads.php" class="btn btn-secondary btn-sm">✕ Clear</a>
    <?php endif; ?>
    <?php if ($dupeOnly): ?>
      <button type="button" onclick="document.getElementById('fl-dupes-input').value='';this.form.submit()"
        class="btn btn-sm" style="background:#fef2f2;color:#ef4444;border:1px solid #fecaca;white-space:nowrap">
        ⚠ Duplicates (<?= $dupeTotalCount ?>) ✕
      </button>
    <?php else: ?>
      <button type="button" onclick="document.getElementById('fl-dupes-input').value='1';this.form.submit()"
        class="btn btn-secondary btn-sm" style="white-space:nowrap">
        ⚠ Duplicates<?php if ($dupeTotalCount > 0): ?> <span
            style="display:inline-block;background:#ef4444;color:#fff;font-size:10px;font-weight:700;padding:0 6px;border-radius:10px;line-height:1.7;margin-left:2px"><?= $dupeTotalCount ?></span><?php endif; ?>
      </button>
    <?php endif; ?>
    <span style="margin-left:auto;font-size:12px;color:var(--muted)">
      <?php if ($archivedView): ?>
        <a href="form_leads.php" style="color:var(--muted);text-decoration:none">View Active</a>
      <?php else: ?>
        <a href="form_leads.php?archived=1" style="color:var(--muted);text-decoration:none">View Archived</a>
      <?php endif; ?>
    </span>
  </form>

  <?php if ($leads): ?>
    <div class="table-wrap">
      <table>
        <?php $qBase = array_filter(['search' => $search, 'status' => $status, 'form_name' => $formName, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'dupes' => $dupeOnly ? '1' : null, 'archived' => $archivedView ? '1' : null, 'page' => $page > 1 ? $page : null]); ?>
        <thead>
          <tr>
            <th><?= fl_sortLink('submission_id', 'Submission ID', $sort, $dir, $qBase) ?></th>
            <th><?= fl_sortLink('name', 'Name', $sort, $dir, $qBase) ?></th>
            <th>Preferred Name</th>
            <th>Email Address</th>
            <th>Phone</th>
            <th><?= fl_sortLink('form_name', 'Form Name', $sort, $dir, $qBase) ?></th>
            <th><?= fl_sortLink('lead_date', 'Lead Date', $sort, $dir, $qBase) ?></th>
            <th><?= fl_sortLink('lead_status', 'Status', $sort, $dir, $qBase) ?></th>
            <th style="width:100px">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($leads as $lead):
            $leadDateTs = strtotime($lead['lead_date'] ?: $lead['created_at']);
            $isNewLead = (time() - $leadDateTs) < 86400;
            $formLabel = preg_replace('/^Elementor Form:\s*/i', '', $lead['source'] ?? '');
            ?>
            <tr>
              <!-- Submission ID -->
              <td>
                <?php if (!empty($lead['submission_id'])): ?>
                  <span style="font-size:12px;color:#d53f8c;font-weight:600">#<?= clean($lead['submission_id']) ?></span>
                <?php else: ?>
                  <span style="color:var(--muted)">—</span>
                <?php endif; ?>
              </td>

              <!-- Name -->
              <td>
                <a href="lead_view.php?id=<?= $lead['id'] ?>&back=form_leads"
                  style="font-weight:600;color:var(--teal);text-decoration:none;display:inline-flex;align-items:center;gap:6px">
                  <?= clean($lead['first_name'] . ' ' . $lead['last_name']) ?>
                  <?php if ($isNewLead): ?>
                    <span style="font-size:11px;font-weight:600;background:#dcfce7;color:#15803d;
                           padding:1px 7px;border-radius:20px;border:1px solid #bbf7d0;white-space:nowrap">New</span>
                  <?php endif; ?>
                </a>
                <?= fl_duplicateBadge($lead, $dupFormEmails, $dupFormPhones, $dupFormNames) ?>
              </td>

              <!-- Preferred Name -->
              <td style="font-size:13px;color:var(--muted)"><?= clean($lead['preferred_name'] ?? '') ?: '—' ?></td>

              <!-- Email -->
              <td style="font-size:13px"><?= clean($lead['email']) ?></td>

              <!-- Phone -->
              <td style="font-size:13px"><?= clean($lead['phone'] ?: '—') ?></td>

              <!-- Form Name -->
              <td>
                <span style="display:inline-block;font-size:12px;font-weight:500;
                         background:#fdf4ff;color:#d53f8c;border:1px solid #f0abfc;
                         padding:2px 10px;border-radius:20px;white-space:nowrap">
                  <?= clean($formLabel ?: '—') ?>
                </span>
              </td>

              <!-- Lead Date -->
              <td style="font-size:12px;color:var(--muted);white-space:nowrap">
                <?= $lead['lead_date'] ? formatDateTime($lead['lead_date']) : formatDateTime($lead['created_at']) ?>
              </td>

              <!-- Status -->
              <td><?= fl_statusBadge($lead['status'] ?? 'new') ?></td>

              <!-- Actions -->
              <td>
                <div class="crm-actions-wrap" style="position:relative;display:inline-block">
                  <button class="crm-actions-toggle" style="display:inline-flex;align-items:center;gap:5px;padding:5px 10px;
                       border-radius:7px;background:var(--bg);border:1px solid var(--border);
                       color:var(--slate);cursor:pointer;font-size:12px;font-weight:600;white-space:nowrap"
                    onclick="toggleActionsMenu(this)">
                    Actions <span style="font-size:10px">▾</span>
                  </button>
                  <div class="crm-actions-menu" style="display:none;position:absolute;right:0;top:calc(100% + 4px);
                       min-width:160px;background:#fff;border:1px solid var(--border);
                       border-radius:10px;box-shadow:0 4px 16px rgba(0,0,0,.1);z-index:100;overflow:hidden">
                    <a href="lead_view.php?id=<?= $lead['id'] ?>&back=form_leads" style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                          color:var(--slate);text-decoration:none" onmouseover="this.style.background='#f1f5f9'"
                      onmouseout="this.style.background=''">
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                        <circle cx="12" cy="12" r="3" />
                      </svg> View
                    </a>
                    <a href="lead_edit.php?id=<?= $lead['id'] ?>&back=form_leads" style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                          color:var(--slate);text-decoration:none" onmouseover="this.style.background='#f1f5f9'"
                      onmouseout="this.style.background=''">
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7" />
                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z" />
                      </svg> Edit
                    </a>
                    <?php if ($lead['status'] === 'enrolled'): ?>
                      <?php if (!empty($lead['booking_id'])): ?>
                        <a href="appointment_view.php?id=<?= $lead['booking_id'] ?>" style="display:flex;align-items:center;gap:8px;padding:8px 14px;font-size:13px;
                          color:#3b82f6;text-decoration:none" onmouseover="this.style.background='#eff6ff'"
                          onmouseout="this.style.background=''">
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
                          color:#10b981;text-decoration:none" onmouseover="this.style.background='#f0fdf4'"
                          onmouseout="this.style.background=''">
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
                          <button type="submit" name="archive_lead" value="1" onclick="return confirm('Archive this lead?')" style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;font-size:13px;color:#ef4444;background:white;border:0;text-align:left;cursor:pointer">
                            Archive
                          </button>
                        <?php endif; ?>
                      </form>
                      <form method="POST" style="margin:0">
                        <input type="hidden" name="lead_id" value="<?= $lead['id'] ?>">
                        <input type="hidden" name="archived_view" value="<?= $archivedView ? '1' : '' ?>">
                        <button type="submit" name="delete_lead" value="1" onclick="return confirm('Permanently delete this lead and its bookings? This cannot be undone.')" style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 14px;font-size:13px;color:#b91c1c;background:white;border:0;text-align:left;cursor:pointer">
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
          $pArgs = array_filter(['page' => $i, 'search' => $search, 'status' => $status, 'form_name' => $formName, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'dupes' => $dupeOnly ? '1' : null, 'archived' => $archivedView ? '1' : null, 'sort' => $sort !== 'submission_id' ? $sort : null, 'dir' => $dir !== 'DESC' ? $dir : null]);
          ?>
          <a href="?<?= http_build_query($pArgs) ?>" class="page-link <?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
        <?php endfor; ?>
      </div>
    <?php endif; ?>

  <?php else: ?>
    <div class="empty-state">
      <div class="icon">📋</div>
      <h3>No form leads found</h3>
      <p>
        <?= ($search || $status || $formName) ? 'Try adjusting your filters.' : 'Form submissions from Elementor will appear here.' ?>
      </p>
    </div>
  <?php endif; ?>
</div>

<script>
  function toggleActionsMenu(btn) {
    var wrap = btn.closest('.crm-actions-wrap');
    var menu = wrap.querySelector('.crm-actions-menu');
    var isOpen = menu.style.display === 'block';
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

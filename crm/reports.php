<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();
if (($_currentUser['role'] ?? '') !== 'admin') {
    header('Location: index.php');
    exit;
}

// Date range filter
$from = $_GET['from'] ?? date('Y-01-01');
$to   = $_GET['to']   ?? date('Y-12-31');

// Net payout formula: amount - (amount*0.015 + 0.25) * 1.20
// = amount * (1 - 0.015*1.20) - 0.25*1.20
// = amount * 0.982 - 0.30
$netExpr = "(amount_paid * 0.982 - 0.30)";

// Summary stats — net payout based
$summary = $db->prepare("
    SELECT
        COUNT(*) AS total_bookings,
        COALESCE(SUM(amount_paid), 0) AS gross_revenue,
        COALESCE(SUM($netExpr), 0) AS net_revenue,
        COALESCE(AVG(amount_paid), 0) AS avg_booking_value
    FROM appointments
    WHERE status NOT IN ('cancelled','refunded')
    AND DATE(COALESCE(payment_date, created_at)) BETWEEN ? AND ?
");
$summary->execute([$from, $to]);
$summary = $summary->fetch();

// Monthly revenue (net payout)
$monthly = $db->prepare("
    SELECT
        DATE_FORMAT(COALESCE(payment_date, created_at), '%Y-%m') AS ym,
        DATE_FORMAT(COALESCE(payment_date, created_at), '%b %Y') AS label,
        COUNT(*) AS bookings,
        SUM(amount_paid) AS gross,
        SUM($netExpr) AS net
    FROM appointments
    WHERE status NOT IN ('cancelled','refunded')
    AND DATE(COALESCE(payment_date, created_at)) BETWEEN ? AND ?
    GROUP BY ym, label
    ORDER BY ym ASC
");
$monthly->execute([$from, $to]);
$monthly = $monthly->fetchAll();

// Monthly revenue by location vs enrollments
$locationMonthly = $db->prepare("
    SELECT
        DATE_FORMAT(COALESCE(a.payment_date, a.created_at), '%Y-%m') AS ym,
        DATE_FORMAT(COALESCE(a.payment_date, a.created_at), '%b %Y') AS month_label,
        COALESCE(NULLIF(a.training_location,''), NULLIF(c.location,''), 'Unknown') AS location,
        COUNT(*) AS enrollments,
        SUM(a.amount_paid) AS gross,
        SUM(a.amount_paid * 0.982 - 0.30) AS net
    FROM appointments a
    LEFT JOIN courses c ON c.id = a.course_id
    WHERE a.status NOT IN ('cancelled','refunded')
    AND DATE(COALESCE(a.payment_date, a.created_at)) BETWEEN ? AND ?
    GROUP BY ym, month_label, location
    ORDER BY ym ASC, location ASC
");
$locationMonthly->execute([$from, $to]);
$locationMonthly = $locationMonthly->fetchAll();

// Group location data by month for the table
$locationByMonth = [];
$allLocations = [];
foreach ($locationMonthly as $row) {
    $locationByMonth[$row['month_label']][$row['location']] = $row;
    $allLocations[$row['location']] = true;
}
ksort($allLocations);
$allLocations = array_keys($allLocations);

// Leads by source
$sourceStats = $db->query("
    SELECT COALESCE(source,'Unknown') AS source, COUNT(*) AS cnt FROM leads GROUP BY source ORDER BY cnt DESC LIMIT 8
")->fetchAll();

// Leads by qualification
$qualStats = $db->query("
    SELECT COALESCE(qualification,'Not specified') AS qualification, COUNT(*) AS cnt
    FROM leads GROUP BY qualification ORDER BY cnt DESC LIMIT 8
")->fetchAll();

// Leads added per month
$leadsPerMonth = $db->query("
    SELECT DATE_FORMAT(created_at,'%b %Y') AS label,
           DATE_FORMAT(created_at,'%Y-%m') AS ym,
           COUNT(*) AS cnt
    FROM leads
    GROUP BY ym, label
    ORDER BY ym ASC
    LIMIT 12
")->fetchAll();

// Recent cancellations/refunds
$cancellations = $db->query("
    SELECT a.*, CONCAT(l.first_name,' ',l.last_name) AS student_name,
           COALESCE(NULLIF(a.woo_product_name,''), c.name) AS course_name
    FROM appointments a
    JOIN leads l ON l.id = a.lead_id
    LEFT JOIN courses c ON c.id = a.course_id
    WHERE a.status IN ('cancelled','refunded')
    ORDER BY a.updated_at DESC LIMIT 6
")->fetchAll();

renderHeader('Reports', 'reports');
?>

<!-- Date range filter -->
<form method="GET">
  <div class="filter-row" style="margin-bottom:22px">
    <label style="font-size:13px;color:var(--muted);flex-shrink:0">Date range:</label>
    <div class="date-range">
      <input type="date" name="from" value="<?= clean($from) ?>" class="filter-input">
      <span class="date-range-sep">to</span>
      <input type="date" name="to" value="<?= clean($to) ?>" class="filter-input">
    </div>
    <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
    <a href="reports.php" class="btn btn-secondary btn-sm">Reset</a>
    <a href="report_form_messages.php" class="btn btn-primary btn-sm" style="margin-left:auto">
      💬 Form Message Insights →
    </a>
  </div>
</form>

<!-- Summary Stats -->
<div class="stats-grid">
  <div class="stat-card green">
    <div class="stat-label">Gross Revenue</div>
    <div class="stat-value" style="font-size:20px"><?= formatMoney($summary['gross_revenue']) ?></div>
  </div>
  <div class="stat-card teal">
    <div class="stat-label">Net Payout</div>
    <div class="stat-value" style="font-size:20px"><?= formatMoney($summary['net_revenue']) ?></div>
    <div class="stat-sub">After fees &amp; VAT</div>
  </div>
  <div class="stat-card blue">
    <div class="stat-label">Total Bookings</div>
    <div class="stat-value"><?= $summary['total_bookings'] ?></div>
  </div>
  <div class="stat-card purple">
    <div class="stat-label">Avg Booking Value</div>
    <div class="stat-value" style="font-size:20px"><?= formatMoney($summary['avg_booking_value']) ?></div>
  </div>
</div>

<!-- Monthly Revenue Chart (full width) -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <span class="card-title">Monthly Revenue</span>
  </div>
  <?php if ($monthly): ?>
  <canvas id="revenueChart" height="70"></canvas>
  <?php else: ?>
  <div class="empty-state" style="padding:40px"><div class="icon">📈</div><h3>No data for this period</h3></div>
  <?php endif; ?>
</div>

<!-- Monthly Revenue by Location vs Enrollments -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <span class="card-title">Monthly Revenue by Location</span>
  </div>
  <?php if ($locationByMonth): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Month</th>
          <th>Location</th>
          <th style="text-align:right">Enrollments</th>
          <th style="text-align:right">Gross</th>
          <th style="text-align:right">Net Payout</th>
        </tr>
      </thead>
      <tbody>
        <?php
        foreach ($locationByMonth as $month => $locations):
            $monthTotal_enrol = array_sum(array_column($locations, 'enrollments'));
            $monthTotal_gross = array_sum(array_column($locations, 'gross'));
            $monthTotal_net   = array_sum(array_column($locations, 'net'));
            $first = true;
            foreach ($locations as $loc => $row):
        ?>
        <tr>
          <?php if ($first): ?>
          <td rowspan="<?= count($locations) ?>" style="font-weight:600;color:var(--navy);vertical-align:top;padding-top:14px;border-right:1px solid var(--border)">
            <?= clean($month) ?>
          </td>
          <?php $first = false; endif; ?>
          <td style="font-size:13px">
            <span style="display:inline-flex;align-items:center;gap:5px">
              <span style="width:7px;height:7px;border-radius:50%;background:var(--teal);flex-shrink:0"></span>
              <?= clean($loc) ?>
            </span>
          </td>
          <td style="text-align:right;font-weight:600"><?= $row['enrollments'] ?></td>
          <td style="text-align:right;color:var(--muted);font-size:13px"><?= formatMoney($row['gross']) ?></td>
          <td style="text-align:right;font-weight:600;color:var(--success)"><?= formatMoney($row['net']) ?></td>
        </tr>
        <?php endforeach; ?>
        <!-- Month subtotal -->
        <tr style="background:var(--bg)">
          <td></td>
          <td style="font-size:12px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:0.05em">Subtotal</td>
          <td style="text-align:right;font-weight:700"><?= $monthTotal_enrol ?></td>
          <td style="text-align:right;font-weight:600;color:var(--muted)"><?= formatMoney($monthTotal_gross) ?></td>
          <td style="text-align:right;font-weight:700;color:var(--success)"><?= formatMoney($monthTotal_net) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <div class="empty-state" style="padding:30px"><div class="icon">📍</div><h3>No location data for this period</h3></div>
  <?php endif; ?>
</div>

<div class="dash-grid" style="margin-bottom:20px">

  <!-- Lead Sources -->
  <div class="card">
    <div class="card-header"><span class="card-title">Lead Sources</span></div>
    <?php foreach ($sourceStats as $s): ?>
    <?php $pct = $s['cnt'] / max(1, array_sum(array_column($sourceStats,'cnt'))) * 100; ?>
    <div style="margin-bottom:10px">
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span><?= clean($s['source']) ?></span>
        <strong><?= $s['cnt'] ?></strong>
      </div>
      <div style="background:var(--border);border-radius:4px;height:6px">
        <div style="background:var(--teal);height:6px;border-radius:4px;width:<?= $pct ?>%"></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- Qualifications -->
  <div class="card">
    <div class="card-header"><span class="card-title">Student Qualifications</span></div>
    <?php foreach ($qualStats as $q): ?>
    <?php $pct = $q['cnt'] / max(1, array_sum(array_column($qualStats,'cnt'))) * 100; ?>
    <div style="margin-bottom:10px">
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="font-size:12px"><?= clean($q['qualification']) ?></span>
        <strong><?= $q['cnt'] ?></strong>
      </div>
      <div style="background:var(--border);border-radius:4px;height:6px">
        <div style="background:#6366f1;height:6px;border-radius:4px;width:<?= $pct ?>%"></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- Monthly new leads + Cancellations -->
<div class="two-col-main">
  <div class="card">
    <div class="card-header"><span class="card-title">New Leads per Month</span></div>
    <?php if ($leadsPerMonth): ?>
    <canvas id="leadsChart" height="90"></canvas>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-header"><span class="card-title">Recent Cancellations</span></div>
    <?php if ($cancellations): ?>
    <?php foreach ($cancellations as $c): ?>
    <div style="padding:8px 0;border-bottom:1px solid var(--border);font-size:13px">
      <div style="font-weight:500"><?= clean($c['student_name']) ?></div>
      <div style="color:var(--muted);font-size:12px"><?= clean($c['course_name'] ?: '—') ?> · <?= formatDate($c['appointment_date']) ?></div>
      <div style="margin-top:3px"><?= statusBadge($c['status']) ?> <span style="color:var(--muted);font-size:12px"><?= formatMoney($c['amount_paid']) ?></span></div>
    </div>
    <?php endforeach; ?>
    <?php else: ?>
    <p style="color:var(--muted);font-size:13px;padding:20px 0">No cancellations. 🎉</p>
    <?php endif; ?>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
const teal = '#0d9488', border = '#e2e8f0';

<?php if ($monthly): ?>
new Chart(document.getElementById('revenueChart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_column($monthly, 'label')) ?>,
    datasets: [
      {
        label: 'Gross',
        data: <?= json_encode(array_map(fn($r) => round($r['gross'],2), $monthly)) ?>,
        backgroundColor: 'rgba(13,148,136,0.15)',
        borderColor: teal,
        borderWidth: 2,
        borderRadius: 6,
      },
      {
        label: 'Net Payout',
        data: <?= json_encode(array_map(fn($r) => round($r['net'],2), $monthly)) ?>,
        backgroundColor: 'rgba(16,185,129,0.7)',
        borderColor: '#059669',
        borderWidth: 0,
        borderRadius: 6,
      }
    ]
  },
  options: {
    responsive: true,
    plugins: { legend: { position: 'top' } },
    scales: {
      y: { grid: { color: border }, ticks: { callback: v => '£'+v.toLocaleString() } },
      x: { grid: { display: false } }
    }
  }
});
<?php endif; ?>

<?php if ($leadsPerMonth): ?>
new Chart(document.getElementById('leadsChart'), {
  type: 'line',
  data: {
    labels: <?= json_encode(array_column($leadsPerMonth,'label')) ?>,
    datasets: [{
      label: 'New Leads',
      data: <?= json_encode(array_column($leadsPerMonth,'cnt')) ?>,
      borderColor: '#6366f1',
      backgroundColor: 'rgba(99,102,241,0.1)',
      tension: 0.4, fill: true, pointRadius: 4,
      pointBackgroundColor: '#6366f1'
    }]
  },
  options: {
    responsive: true,
    plugins: { legend: { display: false } },
    scales: {
      y: { grid: { color: border }, beginAtZero: true, ticks: { stepSize: 1 } },
      x: { grid: { display: false } }
    }
  }
});
<?php endif; ?>
</script>

<?php renderFooter(); ?>

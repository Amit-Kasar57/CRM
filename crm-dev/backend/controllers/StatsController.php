<?php
/**
 * Stats, dashboard and search handlers.
 * stats: supports optional date_from / date_to query params for the revenue chart.
 */

function handle_dashboard(): void
{
    $claims  = auth_required();
    $db      = getDB();
    $isAdmin = ($claims['role'] ?? '') === 'admin';

    $totalLeads   = (int)$db->query("SELECT COUNT(*) FROM leads WHERE archived = 0")->fetchColumn();
    $enrolled     = (int)$db->query("SELECT COUNT(*) FROM leads WHERE status = 'enrolled'")->fetchColumn();
    $newToday     = (int)$db->query("SELECT COUNT(*) FROM leads WHERE DATE(created_at) = CURDATE()")->fetchColumn();
    $upcomingAppt = (int)$db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date >= CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();
    $todayAppt    = (int)$db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();

    $stats = [
        'total_leads'           => $totalLeads,
        'enrolled'              => $enrolled,
        'new_today'             => $newToday,
        'upcoming_appointments' => $upcomingAppt,
        'today_appointments'    => $todayAppt,
    ];

    if ($isAdmin) {
        $stats['total_revenue'] = (float)$db->query(
            "SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded')"
        )->fetchColumn();
        $stats['month_revenue'] = (float)$db->query(
            "SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded')
             AND MONTH(payment_date)=MONTH(NOW()) AND YEAR(payment_date)=YEAR(NOW())"
        )->fetchColumn();
    }

    $upcoming = $db->query("
        SELECT a.id, a.appointment_date, a.appointment_time, a.status,
               CONCAT(l.first_name,' ',l.last_name) AS student_name, l.phone,
               COALESCE(a.woo_product_name, c.name) AS course_name,
               a.training_location
        FROM   appointments a
        JOIN   leads   l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  a.appointment_date >= CURDATE()
           AND a.status NOT IN ('cancelled','refunded')
        ORDER  BY a.appointment_date ASC, a.appointment_time ASC
        LIMIT  5
    ")->fetchAll();

    $recentLeads = $db->query("
        SELECT id, first_name, last_name, email, phone, status, source, created_at
        FROM   leads
        WHERE  archived = 0
        ORDER  BY created_at DESC
        LIMIT  5
    ")->fetchAll();

    respond(true, 'OK', [
        'stats'        => $stats,
        'upcoming'     => $upcoming,
        'recent_leads' => $recentLeads,
    ]);
}

function handle_stats(): void
{
    $claims = auth_required();
    admin_required($claims);
    $db = getDB();

    // Revenue by month — optional date_from / date_to filters; defaults to last 6 months
    $dateFrom = sget('date_from');
    $dateTo   = sget('date_to');

    $revenueWhere  = "status NOT IN ('cancelled','refunded')";
    $revenueParams = [];

    if ($dateFrom && $dateTo) {
        $revenueWhere .= " AND payment_date BETWEEN ? AND ?";
        $revenueParams = [$dateFrom, $dateTo];
    } elseif ($dateFrom) {
        $revenueWhere .= " AND payment_date >= ?";
        $revenueParams = [$dateFrom];
    } elseif ($dateTo) {
        $revenueWhere .= " AND payment_date <= ?";
        $revenueParams = [$dateTo];
    } else {
        $revenueWhere .= " AND payment_date >= DATE_SUB(NOW(), INTERVAL 6 MONTH)";
    }

    $revStmt = $db->prepare("
        SELECT DATE_FORMAT(payment_date,'%Y-%m') AS month,
               COUNT(*) AS bookings,
               COALESCE(SUM(amount_paid),0) AS revenue
        FROM   appointments
        WHERE  {$revenueWhere}
        GROUP  BY month
        ORDER  BY month ASC
    ");
    $revStmt->execute($revenueParams);

    $leadBreakdown = $db->query("
        SELECT status, COUNT(*) AS count
        FROM   leads WHERE archived = 0
        GROUP  BY status
    ")->fetchAll();

    $apptBreakdown = $db->query("
        SELECT status, COUNT(*) AS count
        FROM   appointments
        GROUP  BY status
    ")->fetchAll();

    $sources = $db->query("
        SELECT COALESCE(source,'Unknown') AS source, COUNT(*) AS count
        FROM   leads WHERE archived = 0
        GROUP  BY source
        ORDER  BY count DESC
        LIMIT  8
    ")->fetchAll();

    respond(true, 'OK', [
        'revenue_by_month'       => $revStmt->fetchAll(),
        'lead_breakdown'         => $leadBreakdown,
        'appointment_breakdown'  => $apptBreakdown,
        'top_sources'            => $sources,
        'filters'                => [
            'date_from' => $dateFrom ?: null,
            'date_to'   => $dateTo   ?: null,
        ],
    ]);
}

function handle_search(): void
{
    $claims = auth_required();
    $db     = getDB();
    $q      = sget('q');

    if (strlen($q) < 2) respond(false, 'Search query must be at least 2 characters.', [], 400, 'ERR_VALIDATION');

    $like = '%' . $q . '%';
    $stmt = $db->prepare("
        SELECT l.id, l.first_name, l.last_name, l.email, l.phone,
               l.status, l.city, l.created_at,
               (SELECT COUNT(*) FROM appointments a WHERE a.lead_id = l.id) AS appointment_count
        FROM   leads l
        WHERE  l.archived = 0
           AND (l.first_name LIKE ? OR l.last_name LIKE ?
                OR l.email LIKE ? OR l.phone LIKE ?
                OR CONCAT(l.first_name,' ',l.last_name) LIKE ?)
        ORDER  BY l.created_at DESC
        LIMIT  30
    ");
    $stmt->execute([$like, $like, $like, $like, $like]);
    $results = $stmt->fetchAll();

    respond(true, 'OK', ['results' => $results, 'count' => count($results)]);
}

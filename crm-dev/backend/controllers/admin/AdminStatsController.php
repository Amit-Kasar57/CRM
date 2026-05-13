<?php
/**
 * Admin stats handlers: dashboard, reports, search
 */

function admin_dashboard(array $user): void
{
    $db = getDB();

    $totalLeads   = (int)$db->query("SELECT COUNT(*) FROM leads WHERE archived = 0")->fetchColumn();
    $enrolled     = (int)$db->query("SELECT COUNT(*) FROM leads WHERE status = 'enrolled' AND archived = 0")->fetchColumn();
    $newToday     = (int)$db->query("SELECT COUNT(*) FROM leads WHERE DATE(created_at) = CURDATE()")->fetchColumn();
    $upcomingAppt = (int)$db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date >= CURDATE() AND status NOT IN ('cancelled','refunded') AND archived = 0")->fetchColumn();
    $todayAppt    = (int)$db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status NOT IN ('cancelled','refunded') AND archived = 0")->fetchColumn();

    $totalRevenue = (float)$db->query("SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded')")->fetchColumn();
    $monthRevenue = (float)$db->query("
        SELECT COALESCE(SUM(amount_paid),0) FROM appointments
        WHERE status NOT IN ('cancelled','refunded')
          AND MONTH(payment_date) = MONTH(NOW()) AND YEAR(payment_date) = YEAR(NOW())
    ")->fetchColumn();

    // Email/SMS automation stats
    $emailPending = 0;
    $smsPending   = 0;
    try {
        $emailPending = (int)$db->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable $e) {}
    try {
        $smsPending = (int)$db->query("SELECT COUNT(*) FROM sms_queue WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable $e) {}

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
           AND a.archived = 0
        ORDER  BY a.appointment_date ASC, a.appointment_time ASC
        LIMIT  10
    ")->fetchAll();

    $recentLeads = $db->query("
        SELECT id, first_name, last_name, email, phone, status, source, created_at
        FROM   leads
        WHERE  archived = 0
        ORDER  BY created_at DESC
        LIMIT  10
    ")->fetchAll();

    respond(true, 'OK', [
        'stats' => [
            'total_leads'           => $totalLeads,
            'enrolled'              => $enrolled,
            'new_today'             => $newToday,
            'upcoming_appointments' => $upcomingAppt,
            'today_appointments'    => $todayAppt,
            'total_revenue'         => $totalRevenue,
            'month_revenue'         => $monthRevenue,
            'email_pending'         => $emailPending,
            'sms_pending'           => $smsPending,
        ],
        'upcoming'     => $upcoming,
        'recent_leads' => $recentLeads,
    ]);
}

function admin_reports(array $user): void
{
    admin_require_role($user);
    $db = getDB();

    $dateFrom = sget('date_from');
    $dateTo   = sget('date_to');

    $dateWhere  = "status NOT IN ('cancelled','refunded')";
    $dateParams = [];
    if ($dateFrom && $dateTo) {
        $dateWhere .= " AND payment_date BETWEEN ? AND ?";
        $dateParams = [$dateFrom, $dateTo];
    } elseif ($dateFrom) {
        $dateWhere .= " AND payment_date >= ?";
        $dateParams = [$dateFrom];
    } elseif ($dateTo) {
        $dateWhere .= " AND payment_date <= ?";
        $dateParams = [$dateTo];
    }

    // Summary
    $sumStmt = $db->prepare("
        SELECT COUNT(*)                               AS total_bookings,
               COALESCE(SUM(amount_paid),0)           AS gross_revenue,
               COALESCE(SUM(amount_paid - COALESCE(transaction_fee,0)),0) AS net_revenue,
               COALESCE(AVG(amount_paid),0)           AS avg_booking_value
        FROM appointments WHERE {$dateWhere}
    ");
    $sumStmt->execute($dateParams);
    $summary = $sumStmt->fetch();

    // Monthly trend
    $monthStmt = $db->prepare("
        SELECT DATE_FORMAT(payment_date,'%Y-%m') AS ym,
               DATE_FORMAT(payment_date,'%b %Y') AS label,
               COUNT(*)                          AS bookings,
               COALESCE(SUM(amount_paid),0)      AS gross,
               COALESCE(SUM(amount_paid - COALESCE(transaction_fee,0)),0) AS net
        FROM appointments WHERE {$dateWhere}
        GROUP BY ym
        ORDER BY ym ASC
    ");
    $monthStmt->execute($dateParams);

    // By location
    $locStmt = $db->prepare("
        SELECT COALESCE(training_location,'Unknown') AS location,
               COUNT(*) AS bookings, COALESCE(SUM(amount_paid),0) AS revenue
        FROM appointments WHERE {$dateWhere}
        GROUP BY location ORDER BY revenue DESC
    ");
    $locStmt->execute($dateParams);

    // By status
    $statusStmt = $db->prepare("
        SELECT status, COUNT(*) AS count
        FROM appointments WHERE {$dateWhere}
        GROUP BY status
    ");
    $statusStmt->execute($dateParams);

    // By source (lead source)
    $srcWhere  = $dateFrom || $dateTo ? str_replace('payment_date', 'l.created_at', $dateWhere) : '1=1';
    $srcParams = $dateFrom || $dateTo ? $dateParams : [];
    $srcStmt   = $db->prepare("
        SELECT COALESCE(l.source,'Unknown') AS source, COUNT(*) AS count
        FROM leads l WHERE {$srcWhere} AND l.archived = 0
        GROUP BY source ORDER BY count DESC LIMIT 10
    ");
    $srcStmt->execute($srcParams);

    // By qualification
    $qualStmt = $db->prepare("
        SELECT COALESCE(l.qualification,'Unknown') AS qualification, COUNT(*) AS count
        FROM leads l WHERE l.archived = 0
        GROUP BY qualification ORDER BY count DESC
    ");
    $qualStmt->execute([]);

    // By course
    $crsStmt = $db->prepare("
        SELECT COALESCE(a.woo_product_name, c.name, 'Unknown') AS course_name,
               COUNT(*) AS bookings, COALESCE(SUM(a.amount_paid),0) AS revenue
        FROM appointments a
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE {$dateWhere}
        GROUP BY course_name ORDER BY revenue DESC
    ");
    $crsStmt->execute($dateParams);

    respond(true, 'OK', [
        'summary'          => $summary,
        'monthly'          => $monthStmt->fetchAll(),
        'by_location'      => $locStmt->fetchAll(),
        'by_status'        => $statusStmt->fetchAll(),
        'by_source'        => $srcStmt->fetchAll(),
        'by_qualification' => $qualStmt->fetchAll(),
        'by_course'        => $crsStmt->fetchAll(),
        'filters'          => ['date_from' => $dateFrom ?: null, 'date_to' => $dateTo ?: null],
    ]);
}

function admin_search(array $user): void
{
    $db = getDB();
    $q  = sget('q');
    if (strlen($q) < 2) respond(false, 'Search query must be at least 2 characters.', [], 400, 'ERR_VALIDATION');

    $like = '%' . $q . '%';

    $leads = $db->prepare("
        SELECT l.id, l.first_name, l.last_name, l.email, l.phone,
               l.status, l.city, l.created_at,
               (SELECT COUNT(*) FROM appointments a WHERE a.lead_id = l.id) AS appointment_count
        FROM   leads l
        WHERE  l.archived = 0
           AND (l.first_name LIKE ? OR l.last_name LIKE ?
                OR l.email LIKE ? OR l.phone LIKE ?
                OR CONCAT(l.first_name,' ',l.last_name) LIKE ?)
        ORDER  BY l.created_at DESC
        LIMIT  20
    ");
    $leads->execute([$like, $like, $like, $like, $like]);

    $appts = $db->prepare("
        SELECT a.id, a.appointment_ref, a.appointment_date, a.status,
               COALESCE(a.woo_product_name, c.name) AS course_name,
               CONCAT(l.first_name,' ',l.last_name) AS student_name,
               l.id AS lead_id
        FROM   appointments a
        JOIN   leads l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  a.archived = 0
           AND (a.appointment_ref LIKE ? OR CONCAT(l.first_name,' ',l.last_name) LIKE ? OR l.email LIKE ?)
        ORDER  BY a.appointment_date DESC
        LIMIT  10
    ");
    $appts->execute([$like, $like, $like]);

    $leadResults = $leads->fetchAll();
    $apptResults = $appts->fetchAll();

    respond(true, 'OK', [
        'results' => $leadResults,
        'appointments' => $apptResults,
        'count'   => count($leadResults),
    ]);
}

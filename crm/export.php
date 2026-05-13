<?php
require_once 'config.php';
requireLogin();

$db   = getDB();
$type = $_GET['type'] ?? 'leads';

// Map of available export types → output filename prefix
$filenameMap = [
    'leads'        => 'leads',
    'appointments' => 'appointments',
    'form_leads'   => 'form_leads',
    'order_leads'  => 'order_leads',
];
$filePrefix = $filenameMap[$type] ?? 'export';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filePrefix . '_export_' . date('Y-m-d') . '.csv"');

$out = fopen('php://output', 'w');
// UTF-8 BOM so Excel renders accented characters correctly
fwrite($out, "\xEF\xBB\xBF");

// Helper: pull the form message body the same way lead_view.php does —
// prefer leads.notes, fall back to the activity_log entry stripped of meta lines.
function fm_form_message(PDO $db, array $lead): string
{
    if (!empty(trim($lead['notes'] ?? ''))) return trim($lead['notes']);
    if (empty($lead['submission_id'])) return '';
    $stmt = $db->prepare(
        "SELECT description FROM activity_log
          WHERE lead_id = ? AND action = 'Elementor Form Submission'
          ORDER BY created_at DESC LIMIT 1"
    );
    $stmt->execute([$lead['id']]);
    $desc = $stmt->fetchColumn();
    if (!$desc) return '';
    $msg = [];
    foreach (explode("\n", $desc) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^(Form|Page URL|Submitted):\s/i', $line)) continue;
        $msg[] = $line;
    }
    return implode("\n", $msg);
}

// ───────────────────────────────────────────────────────────────────────────
// FORM LEADS EXPORT
// Columns: Submission ID, First Name, Last Name, Preferred Name, Email, Phone,
//          Form Name, Source, Message, Lead Date (Submitted), Status, Created At
// Honours filters from form_leads.php: search, status, form_name, dupes, archived.
// ───────────────────────────────────────────────────────────────────────────
if ($type === 'form_leads') {
    $search       = trim($_GET['search'] ?? '');
    $status       = $_GET['status'] ?? '';
    $formName     = $_GET['form_name'] ?? '';
    $dateFrom     = trim($_GET['date_from'] ?? '');
    $dateTo       = trim($_GET['date_to'] ?? '');
    $dupeOnly     = !empty($_GET['dupes']);
    $archivedView = !empty($_GET['archived']);

    $where = [
        $archivedView ? 'l.archived = 1' : 'l.archived = 0',
        "l.source LIKE 'Elementor Form:%'",
        "l.status != 'enrolled'",
    ];
    $params = [];

    if ($search !== '') {
        $where[] = "(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ?)";
        $s = "%$search%";
        array_push($params, $s, $s, $s, $s);
    }
    if ($status !== '') {
        $where[] = "l.status = ?";
        $params[] = $status;
    }
    if ($formName !== '') {
        $where[] = "l.source = ?";
        $params[] = 'Elementor Form: ' . $formName;
    }
    if ($dateFrom !== '') {
        $where[] = "COALESCE(l.lead_date, l.created_at) >= ?";
        $params[] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo !== '') {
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

    fputcsv($out, [
        'Submission ID', 'First Name', 'Last Name', 'Preferred Name',
        'Email', 'Phone', 'Form Name', 'Source', 'Message',
        'Submitted Date', 'Status', 'Created At',
    ]);

    $stmt = $db->prepare("
        SELECT l.id, l.submission_id, l.first_name, l.last_name, l.preferred_name,
               l.email, l.phone, l.source, l.notes, l.status,
               l.lead_date, l.created_at
          FROM leads l
         WHERE $whereSQL
         ORDER BY COALESCE(l.lead_date, l.created_at) DESC, l.id DESC
    ");
    $stmt->execute($params);

    while ($r = $stmt->fetch()) {
        $formLabel = preg_replace('/^Elementor Form:\s*/i', '', $r['source'] ?? '');
        $message   = fm_form_message($db, $r);
        $submitted = $r['lead_date'] ?: $r['created_at'];
        fputcsv($out, [
            $r['submission_id'] ?? '',
            $r['first_name'] ?? '',
            $r['last_name'] ?? '',
            $r['preferred_name'] ?? '',
            $r['email'] ?? '',
            $r['phone'] ?? '',
            $formLabel ?: '',
            $r['source'] ?? '',
            $message,
            $submitted,
            $r['status'] ?? '',
            $r['created_at'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

// ───────────────────────────────────────────────────────────────────────────
// ORDER LEADS EXPORT (one row per most-recent order, matching leads.php list)
// Columns: Order Number, Order Date, Order Status, Course, Course Type,
//          Amount Paid, First Name, Last Name, Preferred Name, Email, Phone,
//          Billing Address (line1, line2, city, county, postcode, country),
//          Shipping Address (line1, line2, city, county, postcode, country, phone),
//          Qualification, Experience, Source, Lead Status, Created At
// Honours filters from leads.php: search, status, woo_status, dupes, archived.
// ───────────────────────────────────────────────────────────────────────────
if ($type === 'order_leads') {
    $search       = trim($_GET['search'] ?? '');
    $status       = $_GET['status'] ?? '';
    $woo_status   = $_GET['woo_status'] ?? '';
    $dateFrom     = trim($_GET['date_from'] ?? '');
    $dateTo       = trim($_GET['date_to'] ?? '');
    $dupeOnly     = !empty($_GET['dupes']);
    $archivedView = !empty($_GET['archived']);

    // Detect optional column
    $hasWooStatus = false;
    try {
        $hasWooStatus = ($db->query("SHOW COLUMNS FROM appointments LIKE 'woo_order_status'")->rowCount() > 0);
    } catch (Throwable $e) {
        $hasWooStatus = false;
    }

    $where = [
        $archivedView ? 'l.archived = 1' : 'l.archived = 0',
        "NOT (l.source LIKE 'Elementor Form:%' AND l.status != 'enrolled')",
    ];
    $params = [];

    if ($search !== '') {
        $where[] = "(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR l.postcode LIKE ? OR l.city LIKE ?)";
        $s = "%$search%";
        array_push($params, $s, $s, $s, $s, $s, $s);
    }
    if ($status !== '') {
        $where[] = "l.status = ?";
        $params[] = $status;
    }
    if ($woo_status !== '' && $hasWooStatus) {
        $where[] = "a.woo_order_status = ?";
        $params[] = $woo_status;
    }
    if ($dateFrom !== '') {
        $where[] = "COALESCE(l.lead_date, l.created_at) >= ?";
        $params[] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo !== '') {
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

    $whereSQL  = implode(' AND ', $where);
    $wooStatus = $hasWooStatus ? 'a.woo_order_status' : "'' AS woo_order_status";

    fputcsv($out, [
        'Order Number', 'Order Date', 'Order Status', 'Course', 'Course Type',
        'Amount Paid',
        'First Name', 'Last Name', 'Preferred Name', 'Email', 'Phone',
        'Billing Address Line 1', 'Billing Address Line 2', 'Billing City', 'Billing County', 'Billing Postcode', 'Billing Country',
        'Shipping Address Line 1', 'Shipping Address Line 2', 'Shipping City', 'Shipping County', 'Shipping Postcode', 'Shipping Country', 'Shipping Phone',
        'Qualification', 'Experience', 'Source', 'Lead Status', 'Lead Created At',
    ]);

    $stmt = $db->prepare("
        SELECT l.*,
               a.woo_order_id,
               $wooStatus,
               a.amount_paid,
               a.appointment_date,
               a.payment_date,
               a.created_at AS order_created_at,
               COALESCE(NULLIF(a.woo_product_name,''), c.name) AS course_name,
               COALESCE(NULLIF(a.course_type,''), c.course_type) AS course_type
          FROM leads l
          LEFT JOIN appointments a ON a.id = (
              SELECT MAX(id) FROM appointments
               WHERE lead_id = l.id
                 AND woo_order_id IS NOT NULL AND woo_order_id != ''
          )
          LEFT JOIN courses c ON c.id = a.course_id
         WHERE $whereSQL
         ORDER BY CAST(COALESCE(a.woo_order_id, l.submission_id) AS UNSIGNED) DESC, l.id DESC
    ");
    $stmt->execute($params);

    while ($r = $stmt->fetch()) {
        $orderDate = $r['payment_date'] ?: $r['appointment_date'] ?: $r['order_created_at'] ?: '';
        fputcsv($out, [
            $r['woo_order_id'] ?? '',
            $orderDate,
            $r['woo_order_status'] ?? '',
            $r['course_name'] ?? '',
            $r['course_type'] ?? '',
            isset($r['amount_paid']) ? number_format((float)$r['amount_paid'], 2, '.', '') : '',
            $r['first_name'] ?? '',
            $r['last_name'] ?? '',
            $r['preferred_name'] ?? '',
            $r['email'] ?? '',
            $r['phone'] ?? '',
            $r['address_line1'] ?? '',
            $r['address_line2'] ?? '',
            $r['city'] ?? '',
            $r['county'] ?? '',
            $r['postcode'] ?? '',
            $r['country'] ?? '',
            $r['shipping_address_line1'] ?? '',
            $r['shipping_address_line2'] ?? '',
            $r['shipping_city'] ?? '',
            $r['shipping_county'] ?? '',
            $r['shipping_postcode'] ?? '',
            $r['shipping_country'] ?? '',
            $r['shipping_phone'] ?? '',
            $r['qualification'] ?? '',
            $r['experience'] ?? '',
            $r['source'] ?? '',
            $r['status'] ?? '',
            $r['created_at'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

// ───────────────────────────────────────────────────────────────────────────
// APPOINTMENTS EXPORT (existing)
// ───────────────────────────────────────────────────────────────────────────
if ($type === 'appointments') {
    fputcsv($out, [
        'Appointment Ref', 'WooCommerce Order ID', 'Student Name', 'Email', 'Phone',
        'Course', 'Location', 'Course Type', 'Appointment Date', 'Duration',
        'Amount Paid', 'Transaction Fee', 'Net', 'Payment Method', 'Payment Ref',
        'Payment Date', 'Status', 'Qualification', 'Experience', 'Notes', 'Created At'
    ]);

    $rows = $db->query("
        SELECT a.appointment_ref, a.woo_order_id,
               CONCAT(l.first_name,' ',l.last_name) AS student_name,
               l.email, l.phone,
               c.name AS course_name, c.location, c.course_type,
               a.appointment_date, a.duration,
               a.amount_paid, a.transaction_fee,
               (a.amount_paid - a.transaction_fee) AS net,
               a.payment_method, a.payment_ref, a.payment_date,
               a.status, l.qualification, l.experience, a.notes, a.created_at
        FROM appointments a
        JOIN leads l ON l.id = a.lead_id
        JOIN courses c ON c.id = a.course_id
        ORDER BY a.appointment_date DESC
    ")->fetchAll();

    foreach ($rows as $r) {
        fputcsv($out, [
            $r['appointment_ref'], $r['woo_order_id'], $r['student_name'],
            $r['email'], $r['phone'], $r['course_name'], $r['location'], $r['course_type'],
            $r['appointment_date'], $r['duration'],
            number_format($r['amount_paid'],2), number_format($r['transaction_fee'],2),
            number_format($r['net'],2),
            $r['payment_method'], $r['payment_ref'], $r['payment_date'],
            $r['status'], $r['qualification'], $r['experience'], $r['notes'], $r['created_at']
        ]);
    }
    fclose($out);
    exit;
}

// ───────────────────────────────────────────────────────────────────────────
// LEGACY/ALL LEADS EXPORT (existing default)
// ───────────────────────────────────────────────────────────────────────────
fputcsv($out, [
    'ID', 'First Name', 'Last Name', 'Email', 'Phone', 'Gender',
    'Address Line 1', 'Address Line 2', 'City', 'County', 'Postcode', 'Country',
    'Qualification', 'Experience', 'Status', 'Source', 'Device Type',
    'Notes', 'Preferred Name on Certificate', 'Total Paid', 'Bookings', 'Created At'
]);

$rows = $db->query("
    SELECT l.*,
           COALESCE(SUM(a.amount_paid),0) AS total_paid,
           COUNT(a.id) AS booking_count
    FROM leads l
    LEFT JOIN appointments a ON a.lead_id = l.id AND a.status NOT IN ('cancelled','refunded')
    GROUP BY l.id
    ORDER BY l.created_at DESC
")->fetchAll();

foreach ($rows as $r) {
    fputcsv($out, [
        $r['id'], $r['first_name'], $r['last_name'], $r['email'], $r['phone'], $r['gender'],
        $r['address_line1'], $r['address_line2'], $r['city'], $r['county'], $r['postcode'], $r['country'],
        $r['qualification'], $r['experience'], $r['status'], $r['source'], $r['device_type'],
        $r['notes'], $r['preferred_name'] ?? '', number_format($r['total_paid'],2), $r['booking_count'], $r['created_at']
    ]);
}

fclose($out);
exit;

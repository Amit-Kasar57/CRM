<?php
/**
 * AppointmentService.php
 * Handles all logic for managing course schedule and bookings.
 */

/**
 * Handles archive, unarchive, and delete actions for appointments.
 */
function handleAppointmentActions($appt_id = null, $postData = null, $appt = null): void
{
    $db = getDB();
    $postData = $postData ?? $_POST;
    $appt_id = $appt_id ?: (int) ($postData['appt_id'] ?? 0);

    if (!$appt_id)
        return;

    if (!$appt) {
        $stmt = $db->prepare("SELECT * FROM appointments WHERE id = ?");
        $stmt->execute([$appt_id]);
        $appt = $stmt->fetch();
    }
    if (!$appt)
        return;

    if (isset($postData['delete_appointment'])) {
        logActivity($appt['lead_id'], $appt_id, 'Booking Deleted', 'Booking permanently deleted from appointment detail');
        try {
            $db->prepare("DELETE FROM email_queue WHERE appointment_id=? AND status='pending'")->execute([$appt_id]);
        } catch (Exception $e) {
        }
        $db->prepare("DELETE FROM appointments WHERE id=?")->execute([$appt_id]);
        setFlash('success', 'Booking deleted.');
        header('Location: appointments.php');
        exit;
    }

    $archived = isset($postData['archive_appointment']) ? 1 : 0;
    $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $appt_id]);
    if ($archived) {
        try {
            $db->prepare("DELETE FROM email_queue WHERE appointment_id=? AND status='pending'")->execute([$appt_id]);
        } catch (Exception $e) {
        }
    }
    logActivity(
        $appt['lead_id'],
        $appt_id,
        $archived ? 'Booking Archived' : 'Booking Unarchived',
        $archived ? 'Booking archived from appointment detail' : 'Booking restored from appointment detail'
    );
    setFlash('success', $archived ? 'Booking archived.' : 'Booking unarchived.');
    header("Location: appointment_view.php?id=$appt_id");
    exit;
}

/**
 * Handles POST data for adding a new appointment.
 */
function handleAppointmentAdd($postData, $wooProducts, $courses)
{
    $db = getDB();
    $currentUser = currentUser();
    $errors = [];
    $data = [
        'lead_id' => '',
        'course_id' => '',
        'appointment_ref' => 'APT-' . strtoupper(substr(uniqid(), -6)),
        'woo_order_id' => '',
        'order_ref' => '',
        'appointment_date' => '',
        'appointment_time' => '09:00',
        'duration' => '1 day',
        'amount_paid' => '',
        'transaction_fee' => '',
        'payment_method' => 'Card',
        'payment_ref' => '',
        'payment_date' => date('Y-m-d'),
        'status' => 'pending',
        'notes' => '',
    ];

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['errors' => [], 'data' => $data];
    }

    foreach ($data as $f => $v) {
        $data[$f] = trim($postData[$f] ?? $v);
    }

    $defaultCourseId = !empty($courses) ? (int) $courses[0]['id'] : 0;
    $courseSelection = $data['course_id'];
    $resolvedCourseId = $defaultCourseId;
    $resolvedProductName = '';
    $resolvedLocation = '';
    $resolvedAddress = '';

    if (str_starts_with($courseSelection, 'c_')) {
        $resolvedCourseId = (int) substr($courseSelection, 2);
    } elseif (str_starts_with($courseSelection, 'w_')) {
        $wooId = (int) substr($courseSelection, 2);
        foreach ($wooProducts as $wp) {
            if ((int) $wp['woo_product_id'] === $wooId) {
                $resolvedProductName = $wp['name'];
                $resolvedLocation = $wp['location'];
                $resolvedAddress = $wp['address'];
                break;
            }
        }
        $resolvedCourseId = $defaultCourseId;
    }

    if (!$data['lead_id'])
        $errors[] = 'Please select a student.';
    if (!$courseSelection || (!str_starts_with($courseSelection, 'c_') && !str_starts_with($courseSelection, 'w_')))
        $errors[] = 'Please select a course or product.';
    if (!$data['appointment_date'])
        $errors[] = 'Appointment date is required.';
    if (($currentUser['role'] ?? '') === 'admin' && ($data['amount_paid'] === '' || !is_numeric($data['amount_paid'])))
        $errors[] = 'Amount paid must be a number.';

    if (($currentUser['role'] ?? '') !== 'admin') {
        $data['amount_paid'] = 0;
        $data['transaction_fee'] = 0;
    }

    if (!$errors) {
        $stmt = $db->prepare("
            INSERT INTO appointments (appointment_ref, lead_id, course_id, woo_order_id, order_ref,
            appointment_date, appointment_time, duration, amount_paid, transaction_fee,
            payment_method, payment_ref, payment_date, status, notes,
            woo_product_name, training_location, training_address)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        $stmt->execute([
            $data['appointment_ref'],
            $data['lead_id'],
            $resolvedCourseId,
            $data['woo_order_id'],
            $data['order_ref'],
            $data['appointment_date'],
            $data['appointment_time'],
            $data['duration'],
            $data['amount_paid'],
            $data['transaction_fee'] ?: 0,
            $data['payment_method'],
            $data['payment_ref'],
            $data['payment_date'] ?: null,
            $data['status'],
            $data['notes'],
            $resolvedProductName ?: null,
            $resolvedLocation ?: null,
            $resolvedAddress ?: null,
        ]);
        $newApptId = $db->lastInsertId();

        processAppointmentStatusAutomations($newApptId, $data['status'], $data['lead_id']);

        logActivity(
            $data['lead_id'],
            $newApptId,
            'Appointment Created',
            'New booking ' . $data['appointment_ref'] . ' created for ' . formatDate($data['appointment_date'])
        );

        setFlash('success', 'Appointment booked successfully!');
        header('Location: appointment_view.php?id=' . $newApptId);
        exit;
    }

    return ['errors' => $errors, 'data' => $data];
}

/**
 * Handles schedule and status updates.
 */
function handleScheduleUpdate($id, $postData, $appt)
{
    $db = getDB();
    $newStatus = $postData['status'] ?? $appt['status'];
    $newDate = $postData['appointment_date'] ?? $appt['appointment_date'];
    $newTime = $postData['appointment_time'] ?? $appt['appointment_time'];
    $newLocation = trim($postData['training_location'] ?? '');
    $newAddress = trim($postData['training_address'] ?? '');
    $newProductName = trim($postData['product_name'] ?? '');

    $saveProductName = $newProductName ?: $appt['woo_product_name'];

    $db->prepare("UPDATE appointments SET status=?, appointment_date=?, appointment_time=?,
                      training_location=?, training_address=?, woo_product_name=?, updated_at=NOW() WHERE id=?")
        ->execute([$newStatus, $newDate, $newTime, $newLocation, $newAddress, $saveProductName, $id]);

    $statusChanged = ($newStatus !== $appt['status']);
    if ($statusChanged) {
        try {
            $db->prepare("UPDATE appointments SET status_changed_at=NOW() WHERE id=?")->execute([$id]);
        } catch (Throwable $e) {
        }
        processAppointmentStatusAutomations($id, $newStatus, $appt['lead_id']);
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

/**
 * Common status automation logic for appointments.
 */
function processAppointmentStatusAutomations($apptId, $newStatus, $leadId)
{
    $db = getDB();
    $leadNewStatus = null;

    if (in_array($newStatus, ['attended', 'completed'])) {
        $db->prepare("UPDATE leads SET status='completed' WHERE id=?")->execute([$leadId]);
        $leadNewStatus = 'completed';
    } elseif ($newStatus === 'cancelled' || $newStatus === 'refunded') {
        $db->prepare("UPDATE leads SET status=? WHERE id=?")->execute([$newStatus, $leadId]);
        $leadNewStatus = $newStatus;
    } elseif (in_array($newStatus, ['paid', 'confirmed'])) {
        $prevLeadStmt = $db->prepare("SELECT status FROM leads WHERE id = ? LIMIT 1");
        $prevLeadStmt->execute([$leadId]);
        $prevLeadStatus = $prevLeadStmt->fetchColumn();

        $db->prepare("UPDATE leads SET status='enrolled' WHERE id=? AND status NOT IN ('completed','cancelled')")->execute([$leadId]);
        if (!in_array($prevLeadStatus, ['enrolled', 'completed', 'cancelled'])) {
            $leadNewStatus = 'enrolled';
        }
    }

    if ($leadNewStatus !== null) {
        require_once __DIR__ . '/../includes/email_trigger.php';
        triggerEmailsOnLeadStatusChange($db, (int) $leadId, $leadNewStatus);
        require_once __DIR__ . '/../includes/sms_trigger.php';
        triggerSmsOnLeadStatusChange($db, (int) $leadId, $leadNewStatus);
    }

    // Check for matching email rules
    require_once __DIR__ . '/../includes/email_trigger.php';
    $checkResult = checkEmailsForStatusChange($db, $apptId, $newStatus);
    if (!empty($checkResult['matching_rules']) || !empty($checkResult['existing_pending'])) {
        $_SESSION['email_check_pending'] = [
            'appt_id' => $apptId,
            'status' => $newStatus,
            'matching_rules' => $checkResult['matching_rules'],
            'existing_pending' => $checkResult['existing_pending'],
        ];
    }

    // Check for matching SMS rules
    require_once __DIR__ . '/../includes/sms_trigger.php';
    $smsCheckResult = checkSmsForStatusChange($db, $apptId, $newStatus);
    if (!empty($smsCheckResult['matching_rules']) || !empty($smsCheckResult['existing_pending'])) {
        $_SESSION['sms_check_pending'] = [
            'appt_id' => $apptId,
            'status' => $newStatus,
            'matching_rules' => $smsCheckResult['matching_rules'],
            'existing_pending' => $smsCheckResult['existing_pending'],
        ];
    }
}

/**
 * Handles AJAX actions for appointments (SMS/Email triggers).
 */
function handleAppointmentAjaxActions(): void
{
    $db = getDB();

    // ── Cancel pending SMS ──
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_pending_sms']) && !empty($_POST['ajax'])) {
        require_once __DIR__ . '/../includes/sms_trigger.php';
        $queueIds = json_decode($_POST['queue_ids'] ?? '[]', true) ?: [];
        $cancelled = cancelPendingSms($db, $queueIds);
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'cancelled' => $cancelled]);
        exit;
    }

    // ── Cancel pending emails ──
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_pending']) && !empty($_POST['ajax'])) {
        require_once __DIR__ . '/../includes/email_trigger.php';
        $queueIds = json_decode($_POST['queue_ids'] ?? '[]', true) ?: [];
        $cancelled = cancelPendingEmails($db, $queueIds);
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'cancelled' => $cancelled]);
        exit;
    }

    // ── Confirm email send ──
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_email_send']) && !empty($_POST['ajax'])) {
        require_once __DIR__ . '/../includes/email_trigger.php';
        $appt_id = (int) ($_POST['appt_id'] ?? 0);
        $newStatus = trim($_POST['status'] ?? '');
        $queued = 0;
        if ($appt_id && $newStatus) {
            $tr = triggerEmailsOnStatusChange($db, $appt_id, $newStatus, true);
            $queued = $tr['queued'];
        }
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'queued' => $queued]);
        exit;
    }

    // ── Confirm SMS send ──
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_sms_send']) && !empty($_POST['ajax'])) {
        require_once __DIR__ . '/../includes/sms_trigger.php';
        $appt_id = (int) ($_POST['appt_id'] ?? 0);
        $newStatus = trim($_POST['status'] ?? '');
        $queued = 0;
        if ($appt_id && $newStatus) {
            $tr = triggerSmsOnStatusChange($db, $appt_id, $newStatus, true);
            $queued = $tr['queued'];
        }
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'queued' => $queued]);
        exit;
    }
}

/**
 * Handles attendance status update.
 */
function handleAttendanceUpdate(): void
{
    $db = getDB();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_attendance'])) {
        $appt_id = (int) ($_POST['appt_id'] ?? 0);
        $newStatus = trim($_POST['status'] ?? '');
        $allowed = ['pending', 'paid', 'confirmed', 'attended', 'cancelled', 'refunded', 'no-show'];

        $statusChanged = false;
        $checkResult = ['matching_rules' => [], 'existing_pending' => []];
        $smsResult = ['matching_rules' => [], 'existing_pending' => []];

        if ($appt_id && in_array($newStatus, $allowed)) {
            $prevStmt = $db->prepare("SELECT lead_id, status FROM appointments WHERE id=?");
            $prevStmt->execute([$appt_id]);
            $prevRow = $prevStmt->fetch();

            $db->prepare("UPDATE appointments SET status=?, updated_at=NOW() WHERE id=?")
                ->execute([$newStatus, $appt_id]);

            if ($prevRow) {
                logActivity($prevRow['lead_id'], $appt_id, 'Attendance Updated', 'Status set to: ' . ucfirst($newStatus));
                if ($prevRow['status'] !== $newStatus) {
                    $statusChanged = true;
                    try {
                        $db->prepare("UPDATE appointments SET status_changed_at=NOW() WHERE id=?")->execute([$appt_id]);
                    } catch (Throwable $e) {
                    }

                    require_once __DIR__ . '/../includes/email_trigger.php';
                    $checkResult = checkEmailsForStatusChange($db, $appt_id, $newStatus);

                    require_once __DIR__ . '/../includes/sms_trigger.php';
                    $smsResult = checkSmsForStatusChange($db, $appt_id, $newStatus);
                }
            }
        }

        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'status_changed' => $statusChanged,
                'matching_rules' => $checkResult['matching_rules'],
                'existing_pending' => $checkResult['existing_pending'],
                'sms_matching_rules' => $smsResult['matching_rules'],
                'sms_existing_pending' => $smsResult['existing_pending'],
            ]);
            exit;
        }
        header('Location: appointments.php?' . http_build_query(array_filter([
            'view' => $_POST['view'] ?? '',
            'location' => $_POST['location'] ?? '',
            'course' => $_POST['course'] ?? '',
            'status' => $_POST['status_filter'] ?? '',
            'from' => $_POST['from'] ?? '',
            'to' => $_POST['to'] ?? '',
        ])));
        exit;
    }
}

/**
 * Fetches data for the appointment list view.
 */
function getAppointmentListData(): array
{
    $db = getDB();
    $data = [];

    $data['view'] = $_GET['view'] ?? 'upcoming';
    $data['location'] = trim($_GET['location'] ?? '');
    $data['courseFilter'] = trim($_GET['course'] ?? '');
    $data['from'] = $_GET['from'] ?? '';
    $data['to'] = $_GET['to'] ?? '';
    $data['search'] = trim($_GET['search'] ?? '');
    $data['statusFilter'] = trim($_GET['status'] ?? '');

    $where = [];
    $params = [];

    if ($data['statusFilter'] === 'archived') {
        $where[] = 'a.archived = 1';
    } elseif ($data['statusFilter'] !== '') {
        $where[] = '(a.archived IS NULL OR a.archived = 0)';
        $where[] = 'a.status = ?';
        $params[] = $data['statusFilter'];
    } else {
        $where[] = 'a.status NOT IN (\'cancelled\',\'refunded\')';
        $where[] = '(a.archived IS NULL OR a.archived = 0)';
    }

    if ($data['view'] === 'today') {
        $where[] = 'a.appointment_date = CURDATE()';
    } elseif ($data['view'] === 'upcoming') {
        $where[] = '(a.appointment_date >= CURDATE() OR a.appointment_date IS NULL)';
    } elseif ($data['view'] === 'past') {
        $where[] = 'a.appointment_date < CURDATE()';
    }

    if ($data['from']) {
        $where[] = 'a.appointment_date >= ?';
        $params[] = $data['from'];
    }
    if ($data['to']) {
        $where[] = 'a.appointment_date <= ?';
        $params[] = $data['to'];
    }

    if ($data['location']) {
        $where[] = '(a.training_location = ? OR ((a.training_location IS NULL OR a.training_location = \'\') AND c.location = ?))';
        array_push($params, $data['location'], $data['location']);
    }
    if ($data['courseFilter']) {
        $where[] = '(a.woo_product_name = ? OR ((a.woo_product_name IS NULL OR a.woo_product_name = \'\') AND c.name = ?))';
        array_push($params, $data['courseFilter'], $data['courseFilter']);
    }
    if ($data['search']) {
        $where[] = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR a.woo_order_id LIKE ?)';
        $s = "%" . $data['search'] . "%";
        array_push($params, $s, $s, $s, $s, $s);
    }

    $whereSQL = implode(' AND ', $where);

    // ── Fetch Stats ───────────────────────────────────────────────
    try {
        $statsStmt = $db->query("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN a.appointment_date >= CURDATE() AND a.status NOT IN ('cancelled','refunded') THEN 1 ELSE 0 END) AS upcoming,
                SUM(CASE WHEN a.status = 'attended' THEN 1 ELSE 0 END) AS attended,
                SUM(CASE WHEN a.status = 'no-show'  THEN 1 ELSE 0 END) AS no_show,
                COALESCE(SUM(CASE WHEN a.status NOT IN ('cancelled','refunded') THEN a.amount_paid ELSE 0 END), 0) AS revenue
            FROM appointments a
        ");
        $data['stats'] = $statsStmt ? $statsStmt->fetch() : null;
    } catch (Exception $e) {
        error_log('[AppointmentService] Stats query failed: ' . $e->getMessage());
        $data['stats'] = null;
    }

    if (!$data['stats']) {
        $data['stats'] = ['total' => 0, 'upcoming' => 0, 'attended' => 0, 'no_show' => 0, 'revenue' => 0];
    }

    // ── Fetch All Locations for Filter ─────────────────────────────
    try {
        $locStmt = $db->query("
            SELECT DISTINCT loc FROM (
                SELECT training_location AS loc FROM appointments WHERE training_location IS NOT NULL AND training_location != ''
                UNION
                SELECT location AS loc FROM courses WHERE location IS NOT NULL AND location != ''
            ) as tmp ORDER BY loc
        ");
        $data['locations'] = $locStmt ? $locStmt->fetchAll(PDO::FETCH_COLUMN) : [];
    } catch (Exception $e) {
        $data['locations'] = [];
    }

    // ── Fetch All Course Names for Filter ──────────────────────────
    try {
        $courseStmt = $db->query("
            SELECT DISTINCT cname FROM (
                SELECT woo_product_name AS cname FROM appointments WHERE woo_product_name IS NOT NULL AND woo_product_name != ''
                UNION
                SELECT name AS cname FROM courses WHERE is_active=1 AND name IS NOT NULL AND name != ''
            ) as tmp ORDER BY cname
        ");
        $data['courses'] = $courseStmt ? $courseStmt->fetchAll(PDO::FETCH_COLUMN) : [];
    } catch (Exception $e) {
        $data['courses'] = [];
    }

    // ── Build Main Query ───────────────────────────────────────────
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
            l.shipping_address_line1, l.shipping_city, l.shipping_postcode
        FROM appointments a
        JOIN leads   l ON l.id  = a.lead_id
        JOIN courses c ON c.id  = a.course_id
        WHERE $whereSQL
        ORDER BY
            CASE WHEN a.appointment_date IS NULL THEN 1 ELSE 0 END,
            a.appointment_date " . ($data['view'] === 'past' ? 'DESC' : 'ASC') . ",
            COALESCE(NULLIF(a.training_location,''), c.location, '') ASC,
            a.appointment_time ASC
    ";

    try {
        $stmt = $db->prepare($sql);
        if (!$stmt)
            throw new Exception("Failed to prepare appointments query.");

        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } catch (Exception $e) {
        error_log('[AppointmentService] Main query failed: ' . $e->getMessage());
        $rows = [];
    }

    // ── Post-process Results ────────────────────────────────────────
    $grouped = [];
    foreach ($rows as $r) {
        $key = $r['appointment_date'] ?: 'no-date';
        $grouped[$key][] = $r;
    }
    $data['grouped'] = $grouped;
    $data['rows'] = $rows;

    return $data;
}

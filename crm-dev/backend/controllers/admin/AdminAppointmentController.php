<?php
/**
 * Admin appointment read handlers: appointments, appointment, shipping
 */

function admin_appointments(array $user): void
{
    $db       = getDB();
    $page     = max(1, iget('page') ?: 1);
    $perPage  = 25;
    $offset   = ($page - 1) * $perPage;
    $view     = sget('view');   // upcoming | today | past | all
    $status   = sget('status');
    $location = sget('location');
    $course   = sget('course');
    $dateFrom = sget('date_from');
    $dateTo   = sget('date_to');
    $search   = sget('search');

    $where  = ['a.archived = 0'];
    $params = [];

    if ($view === 'upcoming') {
        $where[] = "a.appointment_date >= CURDATE() AND a.status NOT IN ('cancelled','refunded')";
    } elseif ($view === 'today') {
        $where[] = "a.appointment_date = CURDATE()";
    } elseif ($view === 'past') {
        $where[] = "a.appointment_date < CURDATE()";
    }
    if ($status) {
        $where[]  = 'a.status = ?';
        $params[] = $status;
    }
    if ($location) {
        $where[]  = 'a.training_location = ?';
        $params[] = $location;
    }
    if ($course) {
        $where[]  = 'a.course_id = ?';
        $params[] = (int)$course;
    }
    if ($dateFrom) {
        $where[]  = 'a.appointment_date >= ?';
        $params[] = $dateFrom;
    }
    if ($dateTo) {
        $where[]  = 'a.appointment_date <= ?';
        $params[] = $dateTo;
    }
    if ($search) {
        $like     = '%' . $search . '%';
        $where[]  = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR a.appointment_ref LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like);
    }

    $w  = implode(' AND ', $where);
    $cs = $db->prepare("SELECT COUNT(*) FROM appointments a JOIN leads l ON l.id = a.lead_id WHERE {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT a.id, a.appointment_ref, a.appointment_date, a.appointment_time, a.status,
               a.amount_paid, a.transaction_fee, a.payment_method, a.payment_date,
               a.training_location, a.course_type, a.duration, a.archived,
               COALESCE(a.woo_product_name, c.name) AS course_name,
               l.id AS lead_id,
               CONCAT(l.first_name,' ',l.last_name) AS student_name,
               l.email AS student_email, l.phone AS student_phone
        FROM   appointments a
        JOIN   leads   l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  {$w}
        ORDER  BY a.appointment_date ASC, a.appointment_time ASC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);
    $appointments = $stmt->fetchAll();

    // Stats block
    $statsStmt = $db->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN a.appointment_date >= CURDATE() AND a.status NOT IN ('cancelled','refunded') THEN 1 ELSE 0 END) AS upcoming,
            SUM(CASE WHEN a.status = 'attended' THEN 1 ELSE 0 END) AS attended,
            SUM(CASE WHEN a.status = 'no-show'  THEN 1 ELSE 0 END) AS no_show,
            COALESCE(SUM(CASE WHEN a.status NOT IN ('cancelled','refunded') THEN a.amount_paid ELSE 0 END),0) AS revenue
        FROM appointments a
        JOIN leads l ON l.id = a.lead_id
        WHERE {$w}
    ");
    $statsStmt->execute($params);
    $stats = $statsStmt->fetch();

    // Filter option arrays
    $locations = $db->query("SELECT DISTINCT training_location FROM appointments WHERE training_location IS NOT NULL AND training_location <> '' ORDER BY training_location ASC")->fetchAll(PDO::FETCH_COLUMN);
    $courses   = $db->query("SELECT id, name FROM courses ORDER BY name ASC")->fetchAll();

    respond(true, 'OK', [
        'appointments' => $appointments,
        'total'        => $total,
        'page'         => $page,
        'per_page'     => $perPage,
        'total_pages'  => (int)ceil($total / $perPage),
        'stats'        => $stats,
        'locations'    => $locations,
        'courses'      => $courses,
    ]);
}

function admin_appointment(array $user): void
{
    $db = getDB();
    $id = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("
        SELECT a.*,
               COALESCE(a.woo_product_name, c.name) AS course_name,
               c.location AS course_location,
               l.first_name, l.last_name, l.email, l.phone,
               l.gender, l.qualification, l.id AS lead_id
        FROM   appointments a
        JOIN   leads   l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  a.id = ?
        LIMIT  1
    ");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $logStmt = $db->prepare("
        SELECT action, description, created_by, created_at
        FROM   activity_log
        WHERE  appointment_id = ?
        ORDER  BY created_at DESC
        LIMIT  50
    ");
    $logStmt->execute([$id]);

    $emailStmt = $db->prepare("
        SELECT q.id, COALESCE(q.rule_name,'') AS rule_name,
               COALESCE(q.template_title_snapshot, t.title, '(deleted)') AS template_title,
               q.subject, q.status, q.scheduled_at, q.sent_at,
               COALESCE(q.triggered_status,'') AS triggered_status
        FROM   email_queue q
        LEFT   JOIN email_templates t ON t.id = q.template_id
        WHERE  q.appointment_id = ?
        ORDER  BY q.scheduled_at DESC
        LIMIT  50
    ");
    $emailStmt->execute([$id]);

    $smsStmt = $db->prepare("
        SELECT q.id, COALESCE(q.rule_name,'') AS rule_name,
               COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name,
               q.rendered_message, q.status, q.scheduled_at, q.sent_at
        FROM   sms_queue q
        LEFT   JOIN sms_templates t ON t.id = q.template_id
        WHERE  q.appointment_id = ?
        ORDER  BY q.scheduled_at DESC
        LIMIT  50
    ");
    try {
        $smsStmt->execute([$id]);
        $smsHistory = $smsStmt->fetchAll();
    } catch (Throwable $e) {
        $smsHistory = [];
    }

    respond(true, 'OK', [
        'appointment'   => $appt,
        'activity'      => $logStmt->fetchAll(),
        'email_history' => $emailStmt->fetchAll(),
        'sms_history'   => $smsHistory,
    ]);
}

function admin_shipping(array $user): void
{
    $db      = getDB();
    $page    = max(1, iget('page') ?: 1);
    $perPage = 25;
    $offset  = ($page - 1) * $perPage;
    $status  = sget('status');
    $search  = sget('search');

    $where  = [
        "(a.course_type LIKE '%Training + Equipment%' OR c.name LIKE '%Training + Equipment%' OR a.woo_product_name LIKE '%Training + Equipment%')",
        "a.status NOT IN ('cancelled','refunded')",
        "(a.archived IS NULL OR a.archived = 0)",
    ];
    $params = [];

    if ($status) {
        $where[]  = 'a.shipping_status = ?';
        $params[] = $status;
    }
    if ($search) {
        $like    = '%' . $search . '%';
        $where[] = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR a.woo_order_id LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }

    $w  = implode(' AND ', $where);
    $cs = $db->prepare("SELECT COUNT(*) FROM appointments a JOIN leads l ON l.id = a.lead_id LEFT JOIN courses c ON c.id = a.course_id WHERE {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT a.id, a.woo_order_id, a.created_at AS order_date,
               a.shipping_status, a.shipping_date, COALESCE(a.archived,0) AS archived,
               a.shipping_first_name, a.shipping_last_name,
               a.shipping_address_line1 AS appt_ship_addr1, a.shipping_address_line2 AS appt_ship_addr2,
               a.shipping_city AS appt_ship_city, a.shipping_county AS appt_ship_county,
               a.shipping_postcode AS appt_ship_postcode, a.shipping_country AS appt_ship_country,
               a.shipping_phone AS appt_ship_phone,
               l.id AS lead_id, l.first_name, l.last_name,
               l.shipping_address_line1, l.shipping_address_line2, l.shipping_city,
               l.shipping_county, l.shipping_postcode, l.shipping_country,
               l.shipping_phone, l.phone,
               l.address_line1, l.city AS billing_city, l.postcode AS billing_postcode,
               c.name AS course_name, a.course_type, a.woo_product_name
        FROM   appointments a
        JOIN   leads l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  {$w}
        ORDER  BY a.created_at DESC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);

    respond(true, 'OK', [
        'orders'      => $stmt->fetchAll(),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int)ceil($total / $perPage),
    ]);
}

// ── Mutations ─────────────────────────────────────────────────────────────────

function admin_appointment_create(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db     = getDB();
    $b      = body();

    $leadId   = (int)($b['lead_id'] ?? 0);
    $courseId = (int)($b['course_id'] ?? 0);
    $apptDate = s($b['appointment_date'] ?? '');

    if (!$leadId)   respond(false, 'lead_id is required.', [], 400, 'ERR_VALIDATION');
    if (!$apptDate) respond(false, 'appointment_date is required.', [], 400, 'ERR_VALIDATION');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $apptDate)) {
        respond(false, 'appointment_date must be YYYY-MM-DD.', [], 400, 'ERR_VALIDATION');
    }

    $stmt = $db->prepare("SELECT id FROM leads WHERE id = ? AND archived = 0 LIMIT 1");
    $stmt->execute([$leadId]);
    if (!$stmt->fetch()) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $trainingLocation = s($b['training_location'] ?? '');
    $trainingAddress  = s($b['training_address']  ?? '');
    $courseType       = null;

    if ($courseId) {
        $cStmt = $db->prepare("SELECT id, location, address, course_type FROM courses WHERE id = ? LIMIT 1");
        $cStmt->execute([$courseId]);
        $course = $cStmt->fetch();
        if (!$course) respond(false, 'Course not found.', [], 404, 'ERR_NOT_FOUND');
        if (!$trainingLocation) $trainingLocation = $course['location'] ?? '';
        if (!$trainingAddress)  $trainingAddress  = $course['address']  ?? '';
        $courseType = $course['course_type'];
    }

    $validStatuses = ['pending','paid','confirmed','attended','cancelled','refunded','no-show'];
    $status  = in_array($b['status'] ?? '', $validStatuses, true) ? $b['status'] : 'pending';
    $apptRef = 'APT-' . strtoupper(substr(uniqid(), -6));
    $payDate = s($b['payment_date'] ?? date('Y-m-d'));

    $db->prepare("
        INSERT INTO appointments
            (appointment_ref, lead_id, course_id, appointment_date, appointment_time,
             duration, amount_paid, transaction_fee, payment_method, payment_ref,
             payment_date, status, notes, training_location, training_address, course_type)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ")->execute([
        $apptRef, $leadId, $courseId ?: null, $apptDate,
        s($b['appointment_time']  ?? '09:00'),
        s($b['duration']          ?? '1 day'),
        (float)($b['amount_paid']     ?? 0),
        (float)($b['transaction_fee'] ?? 0),
        s($b['payment_method']    ?? 'Card'),
        s($b['payment_ref']       ?? ''),
        $payDate ?: null,
        $status,
        s($b['notes']             ?? ''),
        $trainingLocation ?: null,
        $trainingAddress  ?: null,
        $courseType,
    ]);

    $apptId = (int)$db->lastInsertId();

    require_once __DIR__ . '/../../includes/email_trigger.php';
    triggerEmailsOnStatusChange($db, $apptId, $status);
    require_once __DIR__ . '/../../includes/sms_trigger.php';
    triggerSmsOnStatusChange($db, $apptId, $status);

    admin_log($user, 'Appointment Created', "Appointment {$apptRef} created via admin panel.", $leadId, $apptId);

    try {
        require_once __DIR__ . '/../../includes/push_notify.php';
        push_notify_admins($db, 'New Appointment', "{$apptRef} booked for " . date('d M Y', strtotime($apptDate)) . '.', [
            'action' => 'appointment_created', 'appointment_id' => $apptId,
        ]);
    } catch (Throwable $e) {
        error_log('[AdminAPI] Push (appointment_create): ' . $e->getMessage());
    }

    respond(true, 'Appointment created.', ['id' => $apptId, 'appointment_ref' => $apptRef], 201);
}

function admin_appointment_update(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $sets   = [];
    $params = [];

    $scalarFields = [
        'appointment_date' => 'string', 'appointment_time' => 'string',
        'duration'         => 'string', 'training_location'=> 'string',
        'training_address' => 'string', 'amount_paid'      => 'float',
        'transaction_fee'  => 'float',  'payment_method'   => 'string',
        'payment_ref'      => 'string', 'payment_date'     => 'string',
        'notes'            => 'string',
    ];
    foreach ($scalarFields as $field => $type) {
        if (!array_key_exists($field, $b)) continue;
        $sets[]   = "{$field} = ?";
        $params[] = $type === 'float' ? (float)$b[$field] : s($b[$field]);
    }

    if (array_key_exists('course_id', $b) && (int)$b['course_id'] > 0) {
        $cStmt = $db->prepare("SELECT id FROM courses WHERE id = ? LIMIT 1");
        $cStmt->execute([(int)$b['course_id']]);
        if (!$cStmt->fetch()) respond(false, 'Course not found.', [], 404, 'ERR_NOT_FOUND');
        $sets[]   = 'course_id = ?';
        $params[] = (int)$b['course_id'];
    }

    $newStatus     = null;
    $statusChanged = false;
    $validStatuses = ['pending','paid','confirmed','attended','cancelled','refunded','no-show'];
    if (array_key_exists('status', $b) && in_array($b['status'], $validStatuses, true)) {
        $newStatus     = $b['status'];
        $statusChanged = ($newStatus !== $appt['status']);
        $sets[]        = 'status = ?';
        $params[]      = $newStatus;
        if ($statusChanged) $sets[] = 'status_changed_at = NOW()';
    }

    if (empty($sets)) respond(false, 'No fields provided to update.', [], 400, 'ERR_VALIDATION');

    $sets[]   = 'updated_at = NOW()';
    $params[] = $id;
    $db->prepare("UPDATE appointments SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);

    $emailCheck = $smsCheck = null;
    if ($statusChanged) {
        require_once __DIR__ . '/../../includes/email_trigger.php';
        $emailCheck = triggerEmailsOnStatusChange($db, $id, $newStatus);
        require_once __DIR__ . '/../../includes/sms_trigger.php';
        $smsCheck   = triggerSmsOnStatusChange($db, $id, $newStatus);
    }

    admin_log($user, 'Appointment Updated', 'Updated via admin panel.' . ($newStatus ? " Status: {$newStatus}." : ''), $appt['lead_id'], $id);

    $stmt = $db->prepare("SELECT * FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    respond(true, 'Appointment updated.', [
        'appointment' => $stmt->fetch(),
        'email_check' => $emailCheck,
        'sms_check'   => $smsCheck,
    ]);
}

function admin_appointment_update_status(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

    $id     = (int)($b['id'] ?? 0);
    $status = s($b['status'] ?? '');
    $validStatuses = ['pending','paid','confirmed','attended','cancelled','refunded','no-show'];

    if (!$id)                                     respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');
    if (!in_array($status, $validStatuses, true)) respond(false, 'Invalid status.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, status, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $db->prepare("UPDATE appointments SET status = ?, status_changed_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$status, $id]);
    admin_log($user, 'Appointment Status Updated', "Status changed from {$appt['status']} to {$status}.", $appt['lead_id'], $id);

    require_once __DIR__ . '/../../includes/email_trigger.php';
    $emailCheck = checkEmailsForStatusChange($db, $id, $status);
    require_once __DIR__ . '/../../includes/sms_trigger.php';
    $smsCheck   = checkSmsForStatusChange($db, $id, $status);

    respond(true, 'Status updated.', ['email_check' => $emailCheck, 'sms_check' => $smsCheck]);
}

function admin_appointment_archive(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id      = (int)($b['id'] ?? 0);
    $archive = ($b['archive'] ?? true) !== false && $b['archive'] !== 'false' && $b['archive'] !== 0;
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $archived = $archive ? 1 : 0;
    $db->prepare("UPDATE appointments SET archived = ?, updated_at = NOW() WHERE id = ?")->execute([$archived, $id]);

    if ($archived) {
        try { $db->prepare("DELETE FROM email_queue WHERE appointment_id = ? AND status = 'pending'")->execute([$id]); } catch (Throwable $e) {}
    }

    $action = $archived ? 'Booking Archived' : 'Booking Unarchived';
    admin_log($user, $action, ($archived ? 'Archived' : 'Unarchived') . ' via admin panel.', $appt['lead_id'], $id);

    respond(true, $archived ? 'Appointment archived.' : 'Appointment unarchived.', ['id' => $id, 'archived' => (bool)$archived]);
}

function admin_appointment_delete(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    try { $db->prepare("DELETE FROM email_queue WHERE appointment_id = ? AND status = 'pending'")->execute([$id]); } catch (Throwable $e) {}
    $db->prepare("DELETE FROM appointments WHERE id = ?")->execute([$id]);
    admin_log($user, 'Appointment Deleted', 'Deleted via admin panel.', $appt['lead_id']);

    respond(true, 'Appointment deleted.', ['deleted' => true]);
}

function admin_appointment_cancel_emails(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db  = getDB();
    $b   = body();
    $ids = array_map('intval', (array)($b['queue_ids'] ?? []));
    if (empty($ids)) respond(false, 'queue_ids is required.', [], 400, 'ERR_VALIDATION');

    require_once __DIR__ . '/../../includes/email_trigger.php';
    respond(true, 'Cancelled.', ['cancelled' => cancelPendingEmails($db, $ids)]);
}

function admin_appointment_cancel_sms(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db  = getDB();
    $b   = body();
    $ids = array_map('intval', (array)($b['queue_ids'] ?? []));
    if (empty($ids)) respond(false, 'queue_ids is required.', [], 400, 'ERR_VALIDATION');

    $ph   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("DELETE FROM sms_queue WHERE id IN ({$ph}) AND status = 'pending'");
    $stmt->execute($ids);
    respond(true, 'Cancelled.', ['cancelled' => $stmt->rowCount()]);
}

function admin_appointment_trigger_email(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db     = getDB();
    $b      = body();
    $apptId = (int)($b['appt_id'] ?? 0);
    $status = s($b['status'] ?? '');
    if (!$apptId || !$status) respond(false, 'appt_id and status are required.', [], 400, 'ERR_VALIDATION');

    require_once __DIR__ . '/../../includes/email_trigger.php';
    $result = triggerEmailsOnStatusChange($db, $apptId, $status, true);
    respond(true, 'Triggered.', ['queued' => $result['queued']]);
}

function admin_appointment_trigger_sms(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db     = getDB();
    $b      = body();
    $apptId = (int)($b['appt_id'] ?? 0);
    $status = s($b['status'] ?? '');
    if (!$apptId || !$status) respond(false, 'appt_id and status are required.', [], 400, 'ERR_VALIDATION');

    require_once __DIR__ . '/../../includes/sms_trigger.php';
    $result = triggerSmsOnStatusChange($db, $apptId, $status, true);
    respond(true, 'Triggered.', ['queued' => $result['queued'] ?? 0]);
}

function admin_shipping_update_status(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db     = getDB();
    $b      = body();
    $apptId = (int)($b['appt_id'] ?? 0);
    $status = s($b['status'] ?? '');
    $allowed = ['pending','processing','shipped','delivered','returned'];

    if (!$apptId)                               respond(false, 'appt_id is required.', [], 400, 'ERR_VALIDATION');
    if (!in_array($status, $allowed, true))     respond(false, 'Invalid shipping status.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$apptId]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $dateSet = in_array($status, ['shipped','delivered']) ? ', shipping_date = COALESCE(shipping_date, CURDATE())' : '';
    $db->prepare("UPDATE appointments SET shipping_status = ?, updated_at = NOW() {$dateSet} WHERE id = ?")->execute([$status, $apptId]);
    admin_log($user, 'Shipping Updated', "Shipping status changed to {$status}.", $appt['lead_id'], $apptId);

    respond(true, 'Shipping status updated.', ['success' => true]);
}

function admin_shipping_update_address(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db     = getDB();
    $b      = body();
    $apptId = (int)($b['appt_id'] ?? 0);
    if (!$apptId) respond(false, 'appt_id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$apptId]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $db->prepare("
        UPDATE appointments SET
            shipping_first_name    = ?,
            shipping_last_name     = ?,
            shipping_address_line1 = ?,
            shipping_address_line2 = ?,
            shipping_city          = ?,
            shipping_county        = ?,
            shipping_postcode      = ?,
            shipping_country       = ?,
            shipping_phone         = ?,
            updated_at             = NOW()
        WHERE id = ?
    ")->execute([
        s($b['shipping_first_name']    ?? ''),
        s($b['shipping_last_name']     ?? ''),
        s($b['shipping_address_line1'] ?? ''),
        s($b['shipping_address_line2'] ?? ''),
        s($b['shipping_city']          ?? ''),
        s($b['shipping_county']        ?? ''),
        s($b['shipping_postcode']      ?? ''),
        s($b['shipping_country']       ?? ''),
        s($b['shipping_phone']         ?? ''),
        $apptId,
    ]);
    admin_log($user, 'Shipping Address Updated', 'Shipping address updated via admin panel.', $appt['lead_id'], $apptId);

    respond(true, 'Shipping address updated.', ['success' => true]);
}

function admin_shipping_archive(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db     = getDB();
    $b      = body();
    $apptId = (int)($b['appt_id'] ?? 0);
    $archive= ($b['archive'] ?? true) !== false && $b['archive'] !== 'false' && $b['archive'] !== 0;
    if (!$apptId) respond(false, 'appt_id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$apptId]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $archived = $archive ? 1 : 0;
    $db->prepare("UPDATE appointments SET archived = ?, updated_at = NOW() WHERE id = ?")->execute([$archived, $apptId]);
    admin_log($user, $archived ? 'Order Archived' : 'Order Unarchived', 'From shipping view.', $appt['lead_id'], $apptId);

    respond(true, 'Done.', ['success' => true]);
}

function admin_shipping_delete(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db     = getDB();
    $b      = body();
    $apptId = (int)($b['appt_id'] ?? 0);
    if (!$apptId) respond(false, 'appt_id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$apptId]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    admin_log($user, 'Order Deleted', 'Deleted from shipping view.', $appt['lead_id'], $apptId);
    $db->prepare("DELETE FROM appointments WHERE id = ?")->execute([$apptId]);

    respond(true, 'Deleted.', ['deleted' => true]);
}

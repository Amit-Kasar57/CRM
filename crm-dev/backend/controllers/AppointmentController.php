<?php
/**
 * Appointment handlers: appointments, appointment, appointment_create,
 *                       appointment_update, appointment_update_status, appointment_archive
 */

function handle_appointments(): void
{
    $claims   = auth_required();
    $db       = getDB();
    $page     = max(1, iget('page') ?: 1);
    $perPage  = 20;
    $offset   = ($page - 1) * $perPage;
    $status   = sget('status');
    $dateFrom = sget('date_from');
    $dateTo   = sget('date_to');
    $upcoming = !empty($_GET['upcoming']);

    $where  = ['a.archived = 0'];
    $params = [];

    if ($upcoming) {
        $where[] = "a.appointment_date >= CURDATE() AND a.status NOT IN ('cancelled','refunded')";
    }
    if ($status) {
        $where[]  = 'a.status = ?';
        $params[] = $status;
    }
    if ($dateFrom) {
        $where[]  = 'a.appointment_date >= ?';
        $params[] = $dateFrom;
    }
    if ($dateTo) {
        $where[]  = 'a.appointment_date <= ?';
        $params[] = $dateTo;
    }

    $w  = implode(' AND ', $where);
    $cs = $db->prepare("SELECT COUNT(*) FROM appointments a WHERE {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT a.id, a.appointment_date, a.appointment_time, a.status,
               a.amount_paid, a.payment_method, a.training_location,
               a.course_type, a.duration, a.appointment_ref,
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

    respond(true, 'OK', [
        'appointments' => $stmt->fetchAll(),
        'total'        => $total,
        'page'         => $page,
        'per_page'     => $perPage,
        'total_pages'  => (int)ceil($total / $perPage),
    ]);
}

function handle_appointment(): void
{
    $claims = auth_required();
    $db     = getDB();
    $id     = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("
        SELECT a.*,
               COALESCE(a.woo_product_name, c.name) AS course_name,
               c.location                            AS course_location,
               l.first_name, l.last_name, l.email, l.phone,
               l.gender, l.qualification, l.id       AS lead_id
        FROM   appointments a
        JOIN   leads   l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  a.id = ?
        LIMIT  1
    ");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $lStmt = $db->prepare("
        SELECT action, description, created_by, created_at
        FROM   activity_log
        WHERE  appointment_id = ?
        ORDER  BY created_at DESC
        LIMIT  20
    ");
    $lStmt->execute([$id]);

    respond(true, 'OK', [
        'appointment' => $appt,
        'activity'    => $lStmt->fetchAll(),
    ]);
}

function handle_appointment_create(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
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
        $cStmt = $db->prepare("SELECT id, location, address, course_type FROM courses WHERE id = ? AND is_active = 1 LIMIT 1");
        $cStmt->execute([$courseId]);
        $course = $cStmt->fetch();
        if (!$course) respond(false, 'Course not found or inactive.', [], 404, 'ERR_NOT_FOUND');
        if (!$trainingLocation) $trainingLocation = $course['location'] ?? '';
        if (!$trainingAddress)  $trainingAddress  = $course['address']  ?? '';
        $courseType = $course['course_type'];
    } else {
        $fStmt    = $db->query("SELECT id FROM courses WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
        $fc       = $fStmt ? $fStmt->fetch() : null;
        $courseId = $fc ? (int)$fc['id'] : 0;
    }

    $validStatuses = ['pending','paid','confirmed','attended','cancelled','refunded','no-show'];
    $status   = in_array($b['status'] ?? '', $validStatuses, true) ? $b['status'] : 'pending';
    $apptRef  = 'APT-' . strtoupper(substr(uniqid(), -6));
    $payDate  = s($b['payment_date'] ?? date('Y-m-d'));

    $db->prepare("
        INSERT INTO appointments
            (appointment_ref, lead_id, course_id, appointment_date, appointment_time,
             duration, amount_paid, transaction_fee, payment_method, payment_ref,
             payment_date, status, notes, training_location, training_address, course_type)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ")->execute([
        $apptRef,
        $leadId,
        $courseId ?: null,
        $apptDate,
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

    require_once __DIR__ . '/../includes/email_trigger.php';
    triggerEmailsOnStatusChange($db, $apptId, $status);
    require_once __DIR__ . '/../includes/sms_trigger.php';
    triggerSmsOnStatusChange($db, $apptId, $status);

    $db->prepare("INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by) VALUES (?,?,?,?,?)")
       ->execute([$leadId, $apptId, 'Appointment Created',
           "Appointment {$apptRef} created via mobile app for " . date('d M Y', strtotime($apptDate)) . '.',
           'Mobile App']);

    try {
        require_once __DIR__ . '/../includes/push_notify.php';
        push_notify_admins($db, 'New Appointment', "{$apptRef} booked for " . date('d M Y', strtotime($apptDate)) . '.', [
            'action'         => 'appointment_created',
            'appointment_id' => $apptId,
        ]);
    } catch (Throwable $e) {
        error_log('[MobileAPI] Push error (appointment_create): ' . $e->getMessage());
    }

    respond(true, 'Appointment created.', [
        'appointment_id'  => $apptId,
        'appointment_ref' => $apptRef,
    ], 201);
}

function handle_appointment_update(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $sets   = [];
    $params = [];

    $scalarFields = [
        'appointment_date' => 'string',
        'appointment_time' => 'string',
        'duration'         => 'string',
        'training_location'=> 'string',
        'training_address' => 'string',
        'amount_paid'      => 'float',
        'transaction_fee'  => 'float',
        'payment_method'   => 'string',
        'payment_ref'      => 'string',
        'payment_date'     => 'string',
        'notes'            => 'string',
    ];

    foreach ($scalarFields as $field => $type) {
        if (!array_key_exists($field, $b)) continue;
        $sets[]   = "{$field} = ?";
        $params[] = $type === 'float' ? (float)$b[$field] : s($b[$field]);
    }

    if (array_key_exists('course_id', $b) && (int)$b['course_id'] > 0) {
        $cStmt = $db->prepare("SELECT id FROM courses WHERE id = ? AND is_active = 1 LIMIT 1");
        $cStmt->execute([(int)$b['course_id']]);
        if (!$cStmt->fetch()) respond(false, 'Course not found or inactive.', [], 404, 'ERR_NOT_FOUND');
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
    $db->prepare("UPDATE appointments SET " . implode(', ', $sets) . " WHERE id = ?")
       ->execute($params);

    if ($statusChanged) {
        require_once __DIR__ . '/../includes/email_trigger.php';
        triggerEmailsOnStatusChange($db, $id, $newStatus);
        require_once __DIR__ . '/../includes/sms_trigger.php';
        triggerSmsOnStatusChange($db, $id, $newStatus);

        try {
            require_once __DIR__ . '/../includes/push_notify.php';
            push_notify_admins($db, 'Appointment Updated', "Status changed to {$newStatus} (Appt #{$id}).", [
                'action'         => 'appointment_status_changed',
                'appointment_id' => $id,
                'status'         => $newStatus,
            ]);
        } catch (Throwable $e) {
            error_log('[MobileAPI] Push error (appointment_update): ' . $e->getMessage());
        }
    }

    $logParts = [];
    if ($newStatus)               $logParts[] = "Status: {$newStatus}";
    if (isset($b['appointment_date']))  $logParts[] = "Date: " . s($b['appointment_date']);
    if (isset($b['training_location'])) $logParts[] = "Location: " . s($b['training_location']);
    $desc = $logParts ? implode(', ', $logParts) : 'Appointment details updated.';

    $db->prepare("INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by) VALUES (?,?,?,?,?)")
       ->execute([$appt['lead_id'], $id, 'Appointment Updated', $desc, 'Mobile App']);

    respond(true, 'Appointment updated.');
}

function handle_appointment_update_status(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $id     = (int)($b['id'] ?? 0);
    $status = s($b['status'] ?? '');
    $validStatuses = ['pending','paid','confirmed','attended','cancelled','refunded','no-show'];

    if (!$id)                                     respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');
    if (!in_array($status, $validStatuses, true)) respond(false, 'Invalid status value.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, status, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $db->prepare("UPDATE appointments SET status = ?, status_changed_at = NOW(), updated_at = NOW() WHERE id = ?")
       ->execute([$status, $id]);

    $db->prepare("INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by) VALUES (?,?,?,?,?)")
       ->execute([$appt['lead_id'], $id, 'Appointment Status Updated',
           "Status changed from {$appt['status']} to {$status}.",
           'Mobile App']);

    if ($appt['status'] !== $status) {
        require_once __DIR__ . '/../includes/email_trigger.php';
        triggerEmailsOnStatusChange($db, $id, $status);
        require_once __DIR__ . '/../includes/sms_trigger.php';
        triggerSmsOnStatusChange($db, $id, $status);

        try {
            require_once __DIR__ . '/../includes/push_notify.php';
            push_notify_admins($db, 'Appointment Updated', "Status changed to {$status} (Appt #{$id}).", [
                'action'         => 'appointment_status_changed',
                'appointment_id' => $id,
                'status'         => $status,
            ]);
        } catch (Throwable $e) {
            error_log('[MobileAPI] Push error (appointment_update_status): ' . $e->getMessage());
        }
    }

    respond(true, 'Appointment status updated.');
}

function handle_appointment_archive(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    admin_required($claims);
    $db      = getDB();
    $b       = body();

    $id      = (int)($b['id'] ?? 0);
    $archive = ($b['archive'] ?? true) !== false && $b['archive'] !== 'false' && $b['archive'] !== 0;
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, lead_id FROM appointments WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $archived = $archive ? 1 : 0;
    $db->prepare("UPDATE appointments SET archived = ?, updated_at = NOW() WHERE id = ?")
       ->execute([$archived, $id]);

    if ($archived) {
        try {
            $db->prepare("DELETE FROM email_queue WHERE appointment_id = ? AND status = 'pending'")->execute([$id]);
        } catch (Throwable $e) {}
    }

    $action = $archived ? 'Booking Archived' : 'Booking Unarchived';
    $desc   = ($archived ? 'Booking archived' : 'Booking unarchived') . ' via mobile app.';
    $db->prepare("INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by) VALUES (?,?,?,?,?)")
       ->execute([$appt['lead_id'], $id, $action, $desc, 'Mobile App']);

    respond(true, $archived ? 'Appointment archived.' : 'Appointment unarchived.');
}

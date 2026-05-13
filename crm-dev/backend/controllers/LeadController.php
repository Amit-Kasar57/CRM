<?php
/**
 * Lead handlers: leads, lead, lead_create, lead_update,
 *                lead_update_status, lead_add_note, lead_archive
 */

function handle_leads(): void
{
    $claims  = auth_required();
    $db      = getDB();
    $page    = max(1, iget('page') ?: 1);
    $perPage = 20;
    $offset  = ($page - 1) * $perPage;
    $status  = sget('status');
    $search  = sget('search');
    $sort    = in_array(sget('sort'), ['created_at', 'lead_date', 'first_name', 'status']) ? sget('sort') : 'created_at';
    $dir     = sget('dir') === 'asc' ? 'ASC' : 'DESC';

    $where  = ['l.archived = 0'];
    $params = [];

    if ($status) {
        $where[]  = 'l.status = ?';
        $params[] = $status;
    }
    if ($search) {
        $where[]  = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ?)';
        $like     = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like);
    }

    $w  = implode(' AND ', $where);
    $cs = $db->prepare("SELECT COUNT(*) FROM leads l WHERE {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT l.id, l.first_name, l.last_name, l.email, l.phone,
               l.status, l.source, l.gender, l.qualification,
               l.city, l.postcode, l.created_at, l.lead_date,
               (SELECT COUNT(*) FROM appointments a WHERE a.lead_id = l.id AND a.archived = 0) AS appointment_count
        FROM   leads l
        WHERE  {$w}
        ORDER  BY l.{$sort} {$dir}
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);

    respond(true, 'OK', [
        'leads'       => $stmt->fetchAll(),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int)ceil($total / $perPage),
    ]);
}

function handle_lead(): void
{
    $claims = auth_required();
    $db     = getDB();
    $id     = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $lead = $stmt->fetch();
    if (!$lead) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $aStmt = $db->prepare("
        SELECT a.*, COALESCE(a.woo_product_name, c.name) AS course_name
        FROM   appointments a
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  a.lead_id = ?
        ORDER  BY a.appointment_date DESC
    ");
    $aStmt->execute([$id]);

    $lStmt = $db->prepare("
        SELECT action, description, created_by, created_at
        FROM   activity_log
        WHERE  lead_id = ?
        ORDER  BY created_at DESC
        LIMIT  30
    ");
    $lStmt->execute([$id]);

    respond(true, 'OK', [
        'lead'         => $lead,
        'appointments' => $aStmt->fetchAll(),
        'activity'     => $lStmt->fetchAll(),
    ]);
}

function handle_lead_create(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $email = strtolower(s($b['email'] ?? ''));
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(false, 'A valid email address is required.', [], 400, 'ERR_VALIDATION');
    }
    if (empty($b['first_name'])) {
        respond(false, 'first_name is required.', [], 400, 'ERR_VALIDATION');
    }

    $validStatuses = ['new','enrolled','not_interested','planned_later','no_answer','refunded','closed'];
    $status        = in_array($b['status'] ?? '', $validStatuses, true) ? $b['status'] : 'new';

    $db->prepare("
        INSERT INTO leads
            (first_name, last_name, email, phone, gender, qualification,
             address_line1, city, postcode, country, status, source, notes, lead_date)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(NULLIF(?,''), CURDATE()))
    ")->execute([
        s($b['first_name']),
        s($b['last_name']     ?? ''),
        $email,
        s($b['phone']         ?? ''),
        $b['gender']          ?? null,
        s($b['qualification'] ?? ''),
        s($b['address_line1'] ?? ''),
        s($b['city']          ?? ''),
        s($b['postcode']      ?? ''),
        s($b['country']       ?? 'United Kingdom'),
        $status,
        s($b['source']        ?? 'Mobile App'),
        s($b['notes']         ?? ''),
        s($b['lead_date']     ?? ''),
    ]);

    $leadId = (int)$db->lastInsertId();

    $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
       ->execute([$leadId, 'Lead Created', 'Lead created via mobile app.', 'Mobile App']);

    try {
        require_once __DIR__ . '/../includes/push_notify.php';
        $firstName = s($b['first_name']);
        $lastName  = s($b['last_name'] ?? '');
        push_notify_admins($db, 'New Lead', trim("{$firstName} {$lastName}") . ' just enquired.', [
            'action'  => 'lead_created',
            'lead_id' => $leadId,
        ]);
    } catch (Throwable $e) {
        error_log('[MobileAPI] Push error (lead_create): ' . $e->getMessage());
    }

    respond(true, 'Lead created.', ['lead_id' => $leadId], 201);
}

function handle_lead_update(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $lead = $stmt->fetch();
    if (!$lead) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $sets   = [];
    $params = [];

    $scalarFields = [
        'first_name', 'last_name', 'phone', 'gender',
        'address_line1', 'address_line2', 'city', 'county', 'postcode', 'country',
        'qualification', 'experience', 'source', 'device_type', 'notes', 'preferred_name',
        'shipping_address_line1', 'shipping_address_line2', 'shipping_city',
        'shipping_county', 'shipping_postcode', 'shipping_country', 'shipping_phone',
    ];

    foreach ($scalarFields as $field) {
        if (!array_key_exists($field, $b)) continue;
        $sets[]   = "{$field} = ?";
        $params[] = s($b[$field]);
    }

    if (array_key_exists('email', $b)) {
        $email = strtolower(s($b['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            respond(false, 'Invalid email address.', [], 400, 'ERR_VALIDATION');
        }
        $sets[]   = 'email = ?';
        $params[] = $email;
    }

    $newStatus     = null;
    $statusChanged = false;
    $validStatuses = ['new','enrolled','not_interested','planned_later','no_answer','refunded','closed'];
    if (array_key_exists('status', $b) && in_array($b['status'], $validStatuses, true)) {
        $newStatus     = $b['status'];
        $statusChanged = ($newStatus !== $lead['status']);
        $sets[]        = 'status = ?';
        $params[]      = $newStatus;
    }

    if (empty($sets)) respond(false, 'No fields provided to update.', [], 400, 'ERR_VALIDATION');

    $sets[]   = 'updated_at = NOW()';
    $params[] = $id;
    $db->prepare("UPDATE leads SET " . implode(', ', $sets) . " WHERE id = ?")
       ->execute($params);

    if ($statusChanged) {
        require_once __DIR__ . '/../includes/email_trigger.php';
        triggerEmailsOnLeadStatusChange($db, $id, $newStatus);
        require_once __DIR__ . '/../includes/sms_trigger.php';
        triggerSmsOnLeadStatusChange($db, $id, $newStatus);
    }

    $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
       ->execute([$id, 'Lead Updated', 'Lead details updated via mobile app.', 'Mobile App']);

    respond(true, 'Lead updated.');
}

function handle_lead_update_status(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $id     = (int)($b['id'] ?? 0);
    $status = s($b['status'] ?? '');
    $validStatuses = ['new','enrolled','not_interested','planned_later','no_answer','refunded','closed'];

    if (!$id)                                     respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');
    if (!in_array($status, $validStatuses, true)) respond(false, 'Invalid status value.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, status FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $lead = $stmt->fetch();
    if (!$lead) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $db->prepare("UPDATE leads SET status = ?, updated_at = NOW() WHERE id = ?")
       ->execute([$status, $id]);

    $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
       ->execute([$id, 'Status Updated', "Status changed from {$lead['status']} to {$status}.", 'Mobile App']);

    if ($lead['status'] !== $status) {
        require_once __DIR__ . '/../includes/email_trigger.php';
        triggerEmailsOnLeadStatusChange($db, $id, $status);
        require_once __DIR__ . '/../includes/sms_trigger.php';
        triggerSmsOnLeadStatusChange($db, $id, $status);
    }

    respond(true, 'Status updated.');
}

function handle_lead_add_note(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $id   = (int)($b['id'] ?? 0);
    $note = s($b['note'] ?? '');
    if (!$id)   respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');
    if (!$note) respond(false, 'note cannot be empty.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, notes FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $lead = $stmt->fetch();
    if (!$lead) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $timestamp   = date('d M Y g:i A');
    $updatedNote = trim($lead['notes'] . "\n\n[{$timestamp}] " . $note);

    $db->prepare("UPDATE leads SET notes = ?, updated_at = NOW() WHERE id = ?")
       ->execute([$updatedNote, $id]);

    $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
       ->execute([$id, 'Note Added', $note, 'Mobile App']);

    respond(true, 'Note added.');
}

function handle_lead_archive(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    admin_required($claims);
    $db      = getDB();
    $b       = body();

    $id      = (int)($b['id'] ?? 0);
    $archive = ($b['archive'] ?? true) !== false && $b['archive'] !== 'false' && $b['archive'] !== 0;
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $archived = $archive ? 1 : 0;
    $db->prepare("UPDATE leads SET archived = ?, updated_at = NOW() WHERE id = ?")
       ->execute([$archived, $id]);

    try {
        $db->prepare("UPDATE appointments SET archived = ?, updated_at = NOW() WHERE lead_id = ?")
           ->execute([$archived, $id]);
    } catch (Throwable $e) {}

    if ($archived) {
        try {
            $db->prepare("DELETE FROM email_queue WHERE lead_id = ? AND status = 'pending'")->execute([$id]);
        } catch (Throwable $e) {}
    }

    $action = $archived ? 'Lead Archived' : 'Lead Unarchived';
    $desc   = ($archived ? 'Lead archived' : 'Lead unarchived') . ' via mobile app.';
    $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
       ->execute([$id, $action, $desc, 'Mobile App']);

    respond(true, $archived ? 'Lead archived.' : 'Lead unarchived.');
}

<?php
/**
 * Admin lead read handlers: leads, lead, form_leads
 */

function admin_leads(array $user): void
{
    $db      = getDB();
    $page    = max(1, iget('page') ?: 1);
    $perPage = 25;
    $offset  = ($page - 1) * $perPage;
    $status  = sget('status');
    $search  = sget('search');
    $sort    = in_array(sget('sort'), ['created_at','lead_date','first_name','status','woo_order_id','lead_type','order_status']) ? sget('sort') : 'created_at';
    $dir     = sget('dir') === 'asc' ? 'ASC' : 'DESC';
    $archived = !empty($_GET['archived']) ? 1 : 0;
    $dupesOnly = !empty($_GET['dupes']);

    $where  = ['l.archived = ?'];
    $params = [$archived];

    if ($status) {
        $where[]  = 'l.status = ?';
        $params[] = $status;
    }
    if ($search) {
        $where[]  = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR CONCAT(l.first_name," ",l.last_name) LIKE ?)';
        $like     = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }

    $w  = implode(' AND ', $where);
    $cs = $db->prepare("SELECT COUNT(*) FROM leads l WHERE {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT l.id, l.first_name, l.last_name, l.email, l.phone,
               l.status, l.source, l.gender, l.qualification,
               l.city, l.postcode, l.created_at, l.lead_date,
               l.woo_order_id, l.woo_order_status, l.woo_product_name,
               (SELECT COUNT(*) FROM appointments a WHERE a.lead_id = l.id AND a.archived = 0) AS appointment_count
        FROM   leads l
        WHERE  {$w}
        ORDER  BY l.{$sort} {$dir}
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);
    $leads = $stmt->fetchAll();

    // Duplicate detection maps
    $dupEmails = $dupPhones = $dupNames = [];
    if (!empty($leads)) {
        try {
            $emailCounts = $db->query("SELECT email, COUNT(*) AS c FROM leads WHERE archived=0 AND email <> '' GROUP BY email HAVING c > 1")->fetchAll();
            foreach ($emailCounts as $r) $dupEmails[$r['email']] = (int)$r['c'];

            $phoneCounts = $db->query("SELECT phone, COUNT(*) AS c FROM leads WHERE archived=0 AND phone <> '' GROUP BY phone HAVING c > 1")->fetchAll();
            foreach ($phoneCounts as $r) $dupPhones[$r['phone']] = (int)$r['c'];

            $nameCounts = $db->query("SELECT CONCAT(first_name,' ',last_name) AS n, COUNT(*) AS c FROM leads WHERE archived=0 GROUP BY n HAVING c > 1")->fetchAll();
            foreach ($nameCounts as $r) $dupNames[$r['n']] = (int)$r['c'];
        } catch (Throwable $e) {}
    }

    if ($dupesOnly) {
        $leads = array_values(array_filter($leads, function ($l) use ($dupEmails, $dupPhones, $dupNames) {
            $name = trim($l['first_name'] . ' ' . $l['last_name']);
            return isset($dupEmails[$l['email']]) || isset($dupPhones[$l['phone']]) || isset($dupNames[$name]);
        }));
        $total = count($leads);
    }

    respond(true, 'OK', [
        'leads'       => $leads,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int)ceil($total / $perPage),
        'dup_emails'  => $dupEmails,
        'dup_phones'  => $dupPhones,
        'dup_names'   => $dupNames,
    ]);
}

function admin_lead(array $user): void
{
    $db = getDB();
    $id = iget('id');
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

    $logStmt = $db->prepare("
        SELECT action, description, created_by, created_at
        FROM   activity_log
        WHERE  lead_id = ?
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
        WHERE  q.lead_id = ?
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
        WHERE  q.lead_id = ?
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
        'lead'          => $lead,
        'appointments'  => $aStmt->fetchAll(),
        'activity'      => $logStmt->fetchAll(),
        'email_history' => $emailStmt->fetchAll(),
        'sms_history'   => $smsHistory,
    ]);
}

function admin_form_leads(array $user): void
{
    $db      = getDB();
    $page    = max(1, iget('page') ?: 1);
    $perPage = 25;
    $offset  = ($page - 1) * $perPage;
    $search  = sget('search');
    $status  = sget('status');

    $where  = ['l.lead_type = "form"'];
    $params = [];

    if ($status) {
        $where[]  = 'l.status = ?';
        $params[] = $status;
    }
    if ($search) {
        $like     = '%' . $search . '%';
        $where[]  = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }

    $w  = implode(' AND ', $where);
    $cs = $db->prepare("SELECT COUNT(*) FROM leads l WHERE {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT l.id, l.first_name, l.last_name, l.email, l.phone,
               l.status, l.source, l.qualification, l.city, l.postcode,
               l.archived, l.created_at
        FROM   leads l
        WHERE  {$w}
        ORDER  BY l.created_at DESC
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

// ── Mutations ─────────────────────────────────────────────────────────────────

function admin_lead_create(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

    $email = strtolower(s($b['email'] ?? ''));
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(false, 'A valid email address is required.', [], 400, 'ERR_VALIDATION');
    }
    if (empty($b['first_name'])) {
        respond(false, 'first_name is required.', [], 400, 'ERR_VALIDATION');
    }

    $validStatuses = ['new','enrolled','not_interested','planned_later','no_answer','refunded','closed'];
    $status        = in_array($b['status'] ?? '', $validStatuses, true) ? $b['status'] : 'new';
    $submissionId  = 'ADM-' . strtoupper(substr(uniqid(), -8));

    $db->prepare("
        INSERT INTO leads
            (submission_id, first_name, last_name, email, phone, gender, qualification,
             experience, address_line1, address_line2, city, county, postcode, country,
             preferred_name, device_type, status, source, notes, lead_date)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,COALESCE(NULLIF(?,''), CURDATE()))
    ")->execute([
        $submissionId,
        s($b['first_name']),
        s($b['last_name']     ?? ''),
        $email,
        s($b['phone']         ?? ''),
        $b['gender']          ?? null,
        s($b['qualification'] ?? ''),
        s($b['experience']    ?? ''),
        s($b['address_line1'] ?? ''),
        s($b['address_line2'] ?? ''),
        s($b['city']          ?? ''),
        s($b['county']        ?? ''),
        s($b['postcode']      ?? ''),
        s($b['country']       ?? 'United Kingdom'),
        s($b['preferred_name']?? ''),
        s($b['device_type']   ?? ''),
        $status,
        s($b['source']        ?? 'Admin'),
        s($b['notes']         ?? ''),
        s($b['lead_date']     ?? ''),
    ]);

    $leadId = (int)$db->lastInsertId();
    admin_log($user, 'Lead Created', 'Lead created via admin panel.', $leadId);

    try {
        require_once __DIR__ . '/../../includes/push_notify.php';
        $name = trim(s($b['first_name']) . ' ' . s($b['last_name'] ?? ''));
        push_notify_admins($db, 'New Lead', "{$name} added via admin.", ['action' => 'lead_created', 'lead_id' => $leadId]);
    } catch (Throwable $e) {
        error_log('[AdminAPI] Push (lead_create): ' . $e->getMessage());
    }

    respond(true, 'Lead created.', ['id' => $leadId], 201);
}

function admin_lead_update(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $lead = $stmt->fetch();
    if (!$lead) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $sets   = [];
    $params = [];

    $scalarFields = [
        'first_name','last_name','phone','gender',
        'address_line1','address_line2','city','county','postcode','country',
        'qualification','experience','source','device_type','notes','preferred_name',
        'shipping_address_line1','shipping_address_line2','shipping_city',
        'shipping_county','shipping_postcode','shipping_country','shipping_phone',
        'lead_date','woo_order_id','woo_order_status','woo_product_name',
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
    $db->prepare("UPDATE leads SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);

    $emailCheck = $smsCheck = null;
    if ($statusChanged) {
        require_once __DIR__ . '/../../includes/email_trigger.php';
        $emailCheck = triggerEmailsOnLeadStatusChange($db, $id, $newStatus);
        require_once __DIR__ . '/../../includes/sms_trigger.php';
        $smsCheck   = triggerSmsOnLeadStatusChange($db, $id, $newStatus);
    }

    admin_log($user, 'Lead Updated', 'Lead details updated via admin panel.', $id);

    $stmt = $db->prepare("SELECT * FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    respond(true, 'Lead updated.', [
        'lead'        => $stmt->fetch(),
        'email_check' => $emailCheck,
        'sms_check'   => $smsCheck,
    ]);
}

function admin_lead_update_status(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

    $id     = (int)($b['id'] ?? 0);
    $status = s($b['status'] ?? '');
    $validStatuses = ['new','enrolled','not_interested','planned_later','no_answer','refunded','closed'];

    if (!$id)                                     respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');
    if (!in_array($status, $validStatuses, true)) respond(false, 'Invalid status.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, status FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $lead = $stmt->fetch();
    if (!$lead) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $db->prepare("UPDATE leads SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$status, $id]);
    admin_log($user, 'Status Updated', "Status changed from {$lead['status']} to {$status}.", $id);

    require_once __DIR__ . '/../../includes/email_trigger.php';
    $emailCheck = checkEmailsForLeadStatusChange($db, $id, $status);
    require_once __DIR__ . '/../../includes/sms_trigger.php';
    $smsCheck   = checkSmsForLeadStatusChange($db, $id, $status);

    respond(true, 'Status updated.', ['email_check' => $emailCheck, 'sms_check' => $smsCheck]);
}

function admin_lead_archive(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id      = (int)($b['id'] ?? 0);
    $archive = ($b['archive'] ?? true) !== false && $b['archive'] !== 'false' && $b['archive'] !== 0;
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    $archived = $archive ? 1 : 0;
    $db->prepare("UPDATE leads SET archived = ?, updated_at = NOW() WHERE id = ?")->execute([$archived, $id]);
    $db->prepare("UPDATE appointments SET archived = ?, updated_at = NOW() WHERE lead_id = ?")->execute([$archived, $id]);

    if ($archived) {
        try { $db->prepare("DELETE FROM email_queue WHERE lead_id = ? AND status = 'pending'")->execute([$id]); } catch (Throwable $e) {}
    }

    $action = $archived ? 'Lead Archived' : 'Lead Unarchived';
    admin_log($user, $action, ($archived ? 'Archived' : 'Unarchived') . ' via admin panel.', $id);

    respond(true, $archived ? 'Lead archived.' : 'Lead unarchived.', ['id' => $id, 'archived' => (bool)$archived]);
}

function admin_lead_delete(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id FROM leads WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) respond(false, 'Lead not found.', [], 404, 'ERR_NOT_FOUND');

    try { $db->prepare("DELETE FROM email_queue WHERE lead_id = ? AND status = 'pending'")->execute([$id]); } catch (Throwable $e) {}
    $db->prepare("DELETE FROM appointments WHERE lead_id = ?")->execute([$id]);
    $db->prepare("DELETE FROM leads WHERE id = ?")->execute([$id]);

    respond(true, 'Lead deleted.', ['deleted' => true]);
}

function admin_lead_add_note(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db = getDB();
    $b  = body();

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

    $db->prepare("UPDATE leads SET notes = ?, updated_at = NOW() WHERE id = ?")->execute([$updatedNote, $id]);
    admin_log($user, 'Note Added', $note, $id);

    respond(true, 'Note added.', ['note' => $updatedNote]);
}

function admin_lead_cancel_emails(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db  = getDB();
    $b   = body();
    $ids = array_map('intval', (array)($b['queue_ids'] ?? []));
    if (empty($ids)) respond(false, 'queue_ids is required.', [], 400, 'ERR_VALIDATION');

    require_once __DIR__ . '/../../includes/email_trigger.php';
    $cancelled = cancelPendingEmails($db, $ids);

    respond(true, 'Cancelled.', ['cancelled' => $cancelled]);
}

function admin_lead_cancel_sms(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db  = getDB();
    $b   = body();
    $ids = array_map('intval', (array)($b['queue_ids'] ?? []));
    if (empty($ids)) respond(false, 'queue_ids is required.', [], 400, 'ERR_VALIDATION');

    $ph        = implode(',', array_fill(0, count($ids), '?'));
    $stmt      = $db->prepare("DELETE FROM sms_queue WHERE id IN ({$ph}) AND status = 'pending'");
    $stmt->execute($ids);
    $cancelled = $stmt->rowCount();

    respond(true, 'Cancelled.', ['cancelled' => $cancelled]);
}

function admin_lead_trigger_email(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db     = getDB();
    $b      = body();
    $leadId = (int)($b['lead_id'] ?? 0);
    $status = s($b['status'] ?? '');
    if (!$leadId || !$status) respond(false, 'lead_id and status are required.', [], 400, 'ERR_VALIDATION');

    require_once __DIR__ . '/../../includes/email_trigger.php';
    $result = triggerEmailsOnLeadStatusChange($db, $leadId, $status, true);

    respond(true, 'Triggered.', ['queued' => $result['queued']]);
}

function admin_lead_trigger_sms(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $db     = getDB();
    $b      = body();
    $leadId = (int)($b['lead_id'] ?? 0);
    $status = s($b['status'] ?? '');
    if (!$leadId || !$status) respond(false, 'lead_id and status are required.', [], 400, 'ERR_VALIDATION');

    require_once __DIR__ . '/../../includes/sms_trigger.php';
    $result = triggerSmsOnLeadStatusChange($db, $leadId, $status, true);

    respond(true, 'Triggered.', ['queued' => $result['queued'] ?? 0]);
}

function admin_form_lead_archive(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $b = body();
    $b['id'] = $b['id'] ?? 0;
    admin_lead_archive($user);
}

function admin_form_lead_delete(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    admin_lead_delete($user);
}

<?php
/**
 * Admin email & SMS read handlers:
 * email_logs, email_preview, sms_logs,
 * email_templates, email_template,
 * sms_templates, sms_template
 */

function admin_email_logs(array $user): void
{
    $db      = getDB();
    $tab     = sget('tab') ?: 'brevo';
    $perPage = 50;

    if ($tab === 'brevo') {
        require_once __DIR__ . '/../../includes/brevo_api.php';

        $bPage    = max(0, iget('bpage'));
        $limit    = 100;
        $params   = [
            'limit'  => $limit,
            'offset' => $bPage * $limit,
            'sort'   => 'desc',
        ];

        $dateFrom = sget('date_from') ?: date('Y-m-d', strtotime('-7 days'));
        $dateTo   = sget('date_to')   ?: date('Y-m-d');
        $email    = sget('email');
        $event    = sget('event');

        if ($dateFrom) $params['startDate'] = $dateFrom;
        if ($dateTo)   $params['endDate']   = $dateTo;
        if ($email)    $params['email']      = $email;
        if ($event)    $params['event']      = $event;

        $result     = brevo_api_get('smtp/statistics/events', $params);
        $brevoError = $result['_error'] ?? '';
        $brevoRows  = $result['events'] ?? [];

        respond(true, 'OK', [
            'tab'         => 'brevo',
            'rows'        => $brevoRows,
            'brevo_error' => $brevoError,
            'filters'     => compact('dateFrom', 'dateTo', 'email', 'event'),
        ]);
    }

    // Pending tab
    $pPage       = max(1, iget('page') ?: 1);
    $offset      = ($pPage - 1) * $perPage;
    $emailFilter = sget('email');

    $where  = ["q.status = 'pending'"];
    $params = [];
    if ($emailFilter) {
        $where[]  = 'q.recipient_email LIKE ?';
        $params[] = '%' . $emailFilter . '%';
    }
    $w = implode(' AND ', $where);

    $cs = $db->prepare("SELECT COUNT(*) FROM email_queue q WHERE {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT q.id, q.recipient_email, q.recipient_name, q.subject, q.status,
               COALESCE(q.attempts,0)                        AS attempts,
               COALESCE(q.last_error, q.error_message,'')    AS last_error,
               q.scheduled_at, q.lead_id,
               COALESCE(q.rule_name,'')                      AS rule_name,
               COALESCE(q.template_title_snapshot, t.title, '(deleted)') AS template_title,
               COALESCE(q.course_date, a.appointment_date)   AS appointment_date
        FROM   email_queue q
        LEFT   JOIN email_templates t ON t.id = q.template_id
        LEFT   JOIN appointments a    ON a.id = q.appointment_id
        WHERE  {$w}
        ORDER  BY q.scheduled_at ASC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);

    $pendingCount = (int)$db->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn();

    respond(true, 'OK', [
        'tab'          => 'pending',
        'rows'         => $stmt->fetchAll(),
        'total'        => $total,
        'page'         => $pPage,
        'per_page'     => $perPage,
        'total_pages'  => (int)ceil($total / $perPage),
        'pending_count'=> $pendingCount,
    ]);
}

function admin_email_preview(array $user): void
{
    $db = getDB();
    $id = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT body_html, subject, recipient_name, recipient_email FROM email_queue WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) respond(false, 'Email not found.', [], 404, 'ERR_NOT_FOUND');

    respond(true, 'OK', $row);
}

function admin_sms_logs(array $user): void
{
    $db      = getDB();
    $page    = max(1, iget('page') ?: 1);
    $perPage = 50;
    $offset  = ($page - 1) * $perPage;
    $search  = sget('search');
    $status  = sget('status');

    $where  = [];
    $params = [];
    if ($search) {
        $like    = '%' . $search . '%';
        $where[] = '(q.recipient_name LIKE ? OR q.phone_number LIKE ? OR q.rendered_message LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    if ($status) {
        $where[]  = 'q.status = ?';
        $params[] = $status;
    }

    $w  = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $cs = $db->prepare("SELECT COUNT(*) FROM sms_queue q {$w}");
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();

    $stmt = $db->prepare("
        SELECT q.*, l.id AS lead_id,
               COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name
        FROM   sms_queue q
        LEFT   JOIN leads l ON l.id = q.lead_id
        LEFT   JOIN sms_templates t ON t.id = q.template_id
        {$w}
        ORDER  BY q.created_at DESC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);

    respond(true, 'OK', [
        'rows'        => $stmt->fetchAll(),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => (int)ceil($total / $perPage),
    ]);
}

function admin_email_templates(array $user): void
{
    $db = getDB();

    $templates = $db->query("
        SELECT t.*,
               COUNT(DISTINCT c.id)                                          AS condition_count,
               COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END)   AS sent_count,
               COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END)   AS pending_count,
               COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END)   AS failed_count
        FROM   email_templates t
        LEFT   JOIN email_conditions c ON c.template_id = t.id
        LEFT   JOIN email_queue q      ON q.template_id = t.id
        GROUP  BY t.id
        ORDER  BY t.is_active DESC, t.title
    ")->fetchAll();

    respond(true, 'OK', ['templates' => $templates, 'total' => count($templates)]);
}

function admin_email_template(array $user): void
{
    $db = getDB();
    $id = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM email_templates WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $template = $stmt->fetch();
    if (!$template) respond(false, 'Template not found.', [], 404, 'ERR_NOT_FOUND');

    $cStmt = $db->prepare("SELECT * FROM email_conditions WHERE template_id = ? ORDER BY id ASC");
    $cStmt->execute([$id]);

    respond(true, 'OK', [
        'template'   => $template,
        'conditions' => $cStmt->fetchAll(),
    ]);
}

function admin_sms_templates(array $user): void
{
    $db = getDB();

    $templates = $db->query("
        SELECT t.*,
               COUNT(DISTINCT c.id)                                        AS condition_count,
               COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END) AS sent_count,
               COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END) AS pending_count,
               COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END) AS failed_count
        FROM   sms_templates t
        LEFT   JOIN sms_conditions c ON c.template_id = t.id
        LEFT   JOIN sms_queue q      ON q.template_id = t.id
        GROUP  BY t.id
        ORDER  BY t.is_active DESC, t.name
    ")->fetchAll();

    respond(true, 'OK', ['templates' => $templates, 'total' => count($templates)]);
}

function admin_sms_template(array $user): void
{
    $db = getDB();
    $id = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM sms_templates WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $template = $stmt->fetch();
    if (!$template) respond(false, 'Template not found.', [], 404, 'ERR_NOT_FOUND');

    $cStmt = $db->prepare("SELECT * FROM sms_conditions WHERE template_id = ? ORDER BY id ASC");
    $cStmt->execute([$id]);

    respond(true, 'OK', [
        'template'   => $template,
        'conditions' => $cStmt->fetchAll(),
    ]);
}

// ── Mutations ─────────────────────────────────────────────────────────────────

function admin_email_queue_cancel(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db      = getDB();
    $queueId = (int)(body()['queue_id'] ?? 0);
    if (!$queueId) respond(false, 'queue_id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("DELETE FROM email_queue WHERE id = ? AND status = 'pending'");
    $stmt->execute([$queueId]);
    respond(true, 'Cancelled.', ['cancelled' => $stmt->rowCount()]);
}

function admin_email_queue_clear(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db   = getDB();
    $type = s(body()['type'] ?? '');
    if (!in_array($type, ['sent','failed'], true)) respond(false, "type must be 'sent' or 'failed'.", [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("DELETE FROM email_queue WHERE status = ?");
    $stmt->execute([$type]);
    respond(true, 'Cleared.', ['cleared' => $stmt->rowCount()]);
}

function admin_sms_queue_cancel(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db      = getDB();
    $queueId = (int)(body()['queue_id'] ?? 0);
    if (!$queueId) respond(false, 'queue_id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("DELETE FROM sms_queue WHERE id = ? AND status = 'pending'");
    $stmt->execute([$queueId]);
    respond(true, 'Cancelled.', ['cancelled' => $stmt->rowCount()]);
}

function admin_sms_queue_clear(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db   = getDB();
    $type = s(body()['type'] ?? '');
    if (!in_array($type, ['sent','failed'], true)) respond(false, "type must be 'sent' or 'failed'.", [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("DELETE FROM sms_queue WHERE status = ?");
    $stmt->execute([$type]);
    respond(true, 'Cleared.', ['cleared' => $stmt->rowCount()]);
}

function admin_email_template_save(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $title    = s($b['name'] ?? $b['title'] ?? '');
    $subject  = s($b['subject'] ?? '');
    $bodyHtml = $b['body_html'] ?? '';
    $isActive = isset($b['is_active']) ? (int)(bool)$b['is_active'] : 1;
    $category = in_array($b['category'] ?? '', ['forms','orders','schedule','shipping']) ? $b['category'] : 'orders';

    if (!$title)   respond(false, 'name/title is required.', [], 400, 'ERR_VALIDATION');
    if (!$subject) respond(false, 'subject is required.', [], 400, 'ERR_VALIDATION');

    $id = (int)($b['id'] ?? 0);
    if ($id) {
        $db->prepare("UPDATE email_templates SET title=?,subject=?,body_html=?,is_active=?,category=?,updated_at=NOW() WHERE id=?")
           ->execute([$title, $subject, $bodyHtml, $isActive, $category, $id]);
    } else {
        $db->prepare("INSERT INTO email_templates (title,subject,body_html,is_active,category) VALUES (?,?,?,?,?)")
           ->execute([$title, $subject, $bodyHtml, $isActive, $category]);
        $id = (int)$db->lastInsertId();
    }

    // Sync conditions
    if (isset($b['conditions']) && is_array($b['conditions'])) {
        $db->prepare("DELETE FROM email_conditions WHERE template_id = ?")->execute([$id]);
        $validDirs = ['after','before','today','immediate','on_date'];
        foreach ($b['conditions'] as $cond) {
            $dir   = in_array($cond['direction'] ?? '', $validDirs, true) ? $cond['direction'] : 'after';
            $days  = in_array($dir, ['immediate','today','on_date']) ? 0 : max(0, (int)($cond['days_after'] ?? 0));
            $time  = $dir === 'immediate' ? '00:00:00' : (preg_match('/^\d{2}:\d{2}$/', $cond['send_time'] ?? '') ? $cond['send_time'] . ':00' : '09:00:00');
            $sdate = $dir === 'on_date' && !empty($cond['specific_date']) ? $cond['specific_date'] : null;
            $db->prepare("INSERT INTO email_conditions (template_id,attendance_status,course_type,days_after,send_time,direction,send_once_per_lead,is_active,specific_date) VALUES (?,?,?,?,?,?,?,?,?)")
               ->execute([$id, $cond['attendance_status'] ?? null, $cond['course_type'] ?? null, $days, $time, $dir, 0, isset($cond['is_active']) ? (int)(bool)$cond['is_active'] : 1, $sdate]);
        }
    }

    respond(true, $b['id'] ? 'Template updated.' : 'Template created.', ['id' => $id]);
}

function admin_email_template_delete(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $id = (int)(body()['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $db->prepare("DELETE FROM email_conditions WHERE template_id = ?")->execute([$id]);
    $db->prepare("DELETE FROM email_templates WHERE id = ?")->execute([$id]);
    respond(true, 'Template deleted.', ['deleted' => true]);
}

function admin_email_template_toggle(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $id = (int)(body()['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, is_active FROM email_templates WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $tmpl = $stmt->fetch();
    if (!$tmpl) respond(false, 'Template not found.', [], 404, 'ERR_NOT_FOUND');

    $newActive = $tmpl['is_active'] ? 0 : 1;
    $db->prepare("UPDATE email_templates SET is_active = ?, updated_at = NOW() WHERE id = ?")->execute([$newActive, $id]);
    respond(true, 'Toggled.', ['id' => $id, 'is_active' => (bool)$newActive]);
}

function admin_email_template_import(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db   = getDB();
    $json = body()['json'] ?? '';
    if (!$json) respond(false, 'json is required.', [], 400, 'ERR_VALIDATION');

    $data = json_decode($json, true);
    if (!is_array($data) || empty($data['title'])) {
        respond(false, 'Invalid JSON structure — missing title.', [], 400, 'ERR_VALIDATION');
    }

    $db->prepare("INSERT INTO email_templates (title,subject,body_html,is_active,category) VALUES (?,?,?,?,?)")
       ->execute([
           $data['title'],
           $data['subject']  ?? '',
           $data['body_html']?? '',
           1,
           in_array($data['category'] ?? '', ['forms','orders','schedule','shipping']) ? $data['category'] : 'orders',
       ]);
    $id = (int)$db->lastInsertId();

    $imported = 0;
    foreach ((array)($data['conditions'] ?? []) as $cond) {
        $dir  = in_array($cond['direction'] ?? '', ['after','before','today','immediate','on_date']) ? $cond['direction'] : 'after';
        $time = $dir === 'immediate' ? '00:00:00' : (preg_match('/^\d{2}:\d{2}$/', $cond['send_time'] ?? '') ? $cond['send_time'] . ':00' : '09:00:00');
        $db->prepare("INSERT INTO email_conditions (template_id,attendance_status,course_type,days_after,send_time,direction,send_once_per_lead,is_active,specific_date) VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$id, $cond['attendance_status'] ?? null, $cond['course_type'] ?? null, max(0, (int)($cond['days_after'] ?? 0)), $time, $dir, 0, 1, $cond['specific_date'] ?? null]);
        $imported++;
    }

    respond(true, 'Template imported.', ['id' => $id, 'imported' => $imported]);
}

function admin_sms_template_save(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $name     = s($b['name'] ?? '');
    $message  = $b['message'] ?? $b['body_text'] ?? '';
    $isActive = isset($b['is_active']) ? (int)(bool)$b['is_active'] : 1;
    $category = in_array($b['category'] ?? '', ['forms','orders','schedule']) ? $b['category'] : 'orders';

    if (!$name)    respond(false, 'name is required.', [], 400, 'ERR_VALIDATION');
    if (!$message) respond(false, 'message is required.', [], 400, 'ERR_VALIDATION');

    $id = (int)($b['id'] ?? 0);
    if ($id) {
        $db->prepare("UPDATE sms_templates SET name=?,body_text=?,is_active=?,category=?,updated_at=NOW() WHERE id=?")
           ->execute([$name, $message, $isActive, $category, $id]);
    } else {
        $db->prepare("INSERT INTO sms_templates (name,body_text,is_active,category) VALUES (?,?,?,?)")
           ->execute([$name, $message, $isActive, $category]);
        $id = (int)$db->lastInsertId();
    }

    if (isset($b['conditions']) && is_array($b['conditions'])) {
        $db->prepare("DELETE FROM sms_conditions WHERE template_id = ?")->execute([$id]);
        $validDirs = ['after','before','today','immediate','on_date'];
        foreach ($b['conditions'] as $cond) {
            $dir  = in_array($cond['direction'] ?? '', $validDirs, true) ? $cond['direction'] : 'after';
            $time = $dir === 'immediate' ? '00:00:00' : (preg_match('/^\d{2}:\d{2}$/', $cond['send_time'] ?? '') ? $cond['send_time'] . ':00' : '09:00:00');
            $db->prepare("INSERT INTO sms_conditions (template_id,attendance_status,course_type,days_after,send_time,direction,send_once_per_lead,is_active,specific_date) VALUES (?,?,?,?,?,?,?,?,?)")
               ->execute([$id, $cond['attendance_status'] ?? null, $cond['course_type'] ?? null, max(0, (int)($cond['days_after'] ?? 0)), $time, $dir, 0, 1, $cond['specific_date'] ?? null]);
        }
    }

    respond(true, $b['id'] ? 'Template updated.' : 'Template created.', ['id' => $id]);
}

function admin_sms_template_delete(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $id = (int)(body()['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $db->prepare("DELETE FROM sms_conditions WHERE template_id = ?")->execute([$id]);
    $db->prepare("DELETE FROM sms_templates WHERE id = ?")->execute([$id]);
    respond(true, 'Template deleted.', ['deleted' => true]);
}

function admin_sms_template_toggle(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $id = (int)(body()['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, is_active FROM sms_templates WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $tmpl = $stmt->fetch();
    if (!$tmpl) respond(false, 'Template not found.', [], 404, 'ERR_NOT_FOUND');

    $newActive = $tmpl['is_active'] ? 0 : 1;
    $db->prepare("UPDATE sms_templates SET is_active = ?, updated_at = NOW() WHERE id = ?")->execute([$newActive, $id]);
    respond(true, 'Toggled.', ['id' => $id, 'is_active' => (bool)$newActive]);
}

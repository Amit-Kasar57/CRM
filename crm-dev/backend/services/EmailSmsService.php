<?php
/**
 * EmailSmsService.php
 * Handles logic for Email/SMS logs and templates.
 */

// ── Email Logs Logic ─────────────────────────────────────────────────────────

/**
 * Handles AJAX requests for email log previews and cancellations.
 */
function handleEmailLogAjax(): void
{
    $db = getDB();
    $_currentUser = currentUser();
    $isAdmin = ($_currentUser['role'] ?? '') === 'admin';

    // ── AJAX: preview pending email ──
    if (isset($_GET['preview'])) {
        $qId = (int)($_GET['preview'] ?? 0);
        header('Content-Type: application/json');
        if ($qId > 0) {
            try {
                $ps = $db->prepare("SELECT body_html, subject, recipient_name, recipient_email FROM email_queue WHERE id=?");
                $ps->execute([$qId]);
                $pr = $ps->fetch();
                echo json_encode($pr ?: ['body_html' => '', 'subject' => 'Not found', 'recipient_name' => '', 'recipient_email' => '']);
            } catch (Throwable $e) {
                echo json_encode(['body_html' => '', 'subject' => 'Error', 'recipient_name' => '', 'recipient_email' => '']);
            }
        } else {
            echo json_encode(['body_html' => '', 'subject' => 'Invalid ID', 'recipient_name' => '', 'recipient_email' => '']);
        }
        exit;
    }

    // ── AJAX: cancel pending email ──
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_queue_item']) && $isAdmin) {
        $queueId   = (int)($_POST['queue_id'] ?? 0);
        $cancelled = 0;
        if ($queueId > 0) {
            $stmt = $db->prepare("DELETE FROM email_queue WHERE id = ? AND status = 'pending'");
            $stmt->execute([$queueId]);
            $cancelled = $stmt->rowCount();
        }
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'cancelled' => $cancelled]);
            exit;
        }
        header('Location: email_logs.php?tab=pending');
        exit;
    }
}

/**
 * Fetches email log data (Brevo history or Pending queue).
 */
function getEmailLogData(): array
{
    $db = getDB();
    $data = [];
    $data['tab'] = $_GET['tab'] ?? 'brevo';

    // Brevo params
    $data['brevoLimit'] = 100;
    $data['brevoPage']  = max(0, (int)($_GET['bpage'] ?? 0));
    $data['emailFilter'] = trim($_GET['email'] ?? '');
    $data['eventFilter'] = $_GET['event'] ?? '';
    $data['dateFrom']    = $_GET['date_from'] ?? date('Y-m-d', strtotime('-7 days'));
    $data['dateTo']      = $_GET['date_to']   ?? date('Y-m-d');

    if ($data['tab'] === 'brevo') {
        require_once '../backend/includes/brevo_api.php';
        $params = ['limit' => $data['brevoLimit'], 'offset' => $data['brevoPage'] * $data['brevoLimit'], 'sort' => 'desc'];
        if ($data['dateFrom'])    $params['startDate'] = $data['dateFrom'];
        if ($data['dateTo'])      $params['endDate']   = $data['dateTo'];
        if ($data['emailFilter']) $params['email']     = $data['emailFilter'];
        if ($data['eventFilter']) $params['event']     = $data['eventFilter'];

        $result = brevo_api_get('smtp/statistics/events', $params);
        $data['brevoError'] = isset($result['_error']) ? $result['_error'] : '';
        $data['brevoRows']  = $result['events'] ?? [];
    }

    // Pending params
    $data['pPage']   = max(1, (int)($_GET['ppage'] ?? 1));
    $perPage         = 50;
    $data['pEmailFilter'] = trim($_GET['pemail'] ?? '');

    if ($data['tab'] === 'pending') {
        $offset       = ($data['pPage'] - 1) * $perPage;
        $where        = ["q.status = 'pending'"];
        $pParams      = [];
        if ($data['pEmailFilter']) { $where[] = 'q.recipient_email LIKE ?'; $pParams[] = '%' . $data['pEmailFilter'] . '%'; }
        $whereClause = 'WHERE ' . implode(' AND ', $where);

        try {
            $cs = $db->prepare("SELECT COUNT(*) FROM email_queue q {$whereClause}");
            $cs->execute($pParams);
            $data['pendingTotal'] = (int)$cs->fetchColumn();
            $data['pendingPages'] = max(1, (int)ceil($data['pendingTotal'] / $perPage));

            $stmt = $db->prepare("
                SELECT q.id, q.recipient_email, q.recipient_name, q.subject, q.status,
                       COALESCE(q.attempts, 0)                             AS attempts,
                       COALESCE(q.last_error, q.error_message)             AS last_error,
                       q.next_attempt_at, q.scheduled_at, q.lead_id,
                       t.title AS template_title,
                       COALESCE(q.course_date, a.appointment_date)         AS appointment_date,
                       t.cc_emails, t.bcc_emails
                FROM   email_queue q
                LEFT   JOIN email_templates t ON t.id = q.template_id
                LEFT   JOIN appointments a    ON a.id = q.appointment_id
                {$whereClause}
                ORDER  BY q.scheduled_at ASC
                LIMIT  {$perPage} OFFSET {$offset}
            ");
            $stmt->execute($pParams);
            $data['pendingRows'] = $stmt->fetchAll();
        } catch (Throwable $e) { $data['pendingRows'] = []; }
    }

    $data['pendingCount'] = (int)$db->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn();
    
    return $data;
}

// ── SMS Logs Logic ───────────────────────────────────────────────────────────

/**
 * Handles AJAX requests for SMS log cancellations.
 */
function handleSmsLogAjax(): void
{
    $db = getDB();
    $_currentUser = currentUser();
    $isAdmin = ($_currentUser['role'] ?? '') === 'admin';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_sms_item']) && $isAdmin) {
        $queueId   = (int)($_POST['queue_id'] ?? 0);
        $cancelled = 0;
        if ($queueId > 0) {
            $stmt = $db->prepare("DELETE FROM sms_queue WHERE id = ? AND status = 'pending'");
            $stmt->execute([queueId]);
            $cancelled = $stmt->rowCount();
        }
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'cancelled' => $cancelled]);
            exit;
        }
        header('Location: sms_logs.php');
        exit;
    }
}

/**
 * Fetches SMS log data.
 */
function getSmsLogData(): array
{
    $db = getDB();
    $data = [];
    $data['page']   = max(1, (int)($_GET['page'] ?? 1));
    $perPage        = 50;
    $data['search'] = trim($_GET['search'] ?? '');
    $data['status'] = $_GET['status'] ?? ''; // ''=all, 'pending', 'sent', 'failed'

    $offset = ($data['page'] - 1) * $perPage;
    $where  = [];
    $params = [];

    if ($data['search']) {
        $where[] = "(recipient_name LIKE ? OR phone_number LIKE ? OR rendered_message LIKE ?)";
        $s = "%{$data['search']}%";
        array_push($params, $s, $s, $s);
    }
    if ($data['status']) {
        $where[] = "status = ?";
        $params[] = $data['status'];
    }

    $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $cs = $db->prepare("SELECT COUNT(*) FROM sms_queue $whereClause");
    $cs->execute($params);
    $data['total'] = (int)$cs->fetchColumn();
    $data['totalPages'] = max(1, (int)ceil($data['total'] / $perPage));

    $stmt = $db->prepare("
        SELECT q.*, l.id AS lead_id, t.title AS template_title
        FROM   sms_queue q
        LEFT   JOIN leads l ON l.id = q.lead_id
        LEFT   JOIN sms_templates t ON t.id = q.template_id
        $whereClause
        ORDER  BY q.created_at DESC
        LIMIT  $perPage OFFSET $offset
    ");
    $stmt->execute($params);
    $data['rows'] = $stmt->fetchAll();

    return $data;
}

// ── Template Logic ───────────────────────────────────────────────────────────

/**
 * Fetches all email templates with condition and queue stats.
 */
function getEmailTemplatesWithStats(string $categoryFilter = ''): array
{
    $db = getDB();
    if ($categoryFilter) {
        $tStmt = $db->prepare("
            SELECT t.*,
                   COUNT(DISTINCT c.id)                                          AS condition_count,
                   COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END)   AS sent_count,
                   COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END)   AS pending_count,
                   COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END)   AS failed_count
            FROM email_templates t
            LEFT JOIN email_conditions c ON c.template_id = t.id
            LEFT JOIN email_queue q      ON q.template_id = t.id
            WHERE t.category = ?
            GROUP BY t.id
            ORDER BY t.is_active DESC, t.title
        ");
        $tStmt->execute([$categoryFilter]);
        return $tStmt->fetchAll();
    } else {
        return $db->query("
            SELECT t.*,
                   COUNT(DISTINCT c.id)                                          AS condition_count,
                   COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END)   AS sent_count,
                   COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END)   AS pending_count,
                   COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END)   AS failed_count
            FROM email_templates t
            LEFT JOIN email_conditions c ON c.template_id = t.id
            LEFT JOIN email_queue q      ON q.template_id = t.id
            GROUP BY t.id
            ORDER BY t.is_active DESC, t.title
        ")->fetchAll();
    }
}

/**
 * Fetches overall email queue stats.
 */
function getEmailQueueStats(): array
{
    return getDB()->query("
        SELECT
          COUNT(CASE WHEN status='pending' THEN 1 END) AS pending,
          COUNT(CASE WHEN status='sent'    THEN 1 END) AS sent,
          COUNT(CASE WHEN status='failed'  THEN 1 END) AS failed
        FROM email_queue
    ")->fetch();
}

/**
 * Fetches recent email sent history.
 */
function getEmailSentHistory(int $limit = 50): array
{
    $db = getDB();
    try {
        return $db->query("
            SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
                   q.sent_at, q.scheduled_at,
                   COALESCE(q.trigger_source,'cron') AS trigger_source,
                   COALESCE(q.rule_name, '') AS rule_name,
                   COALESCE(q.template_title_snapshot, t.title, '(deleted)') AS template_title,
                   COALESCE(q.course_date, a.appointment_date) AS course_date,
                   t.cc_emails, t.bcc_emails
            FROM   email_queue q
            LEFT   JOIN email_templates t ON t.id = q.template_id
            LEFT   JOIN appointments a    ON a.id = q.appointment_id
            WHERE  q.status = 'sent'
            ORDER  BY q.sent_at DESC
            LIMIT  $limit
        ")->fetchAll();
    } catch (Throwable $e) {
        return $db->query("
            SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
                   q.sent_at, q.scheduled_at, 'cron' AS trigger_source,
                   '' AS rule_name,
                   COALESCE(t.title, '(deleted)') AS template_title,
                   NULL AS course_date,
                   t.cc_emails, t.bcc_emails
            FROM   email_queue q
            LEFT   JOIN email_templates t ON t.id = q.template_id
            WHERE  q.status = 'sent'
            ORDER  BY q.sent_at DESC
            LIMIT  $limit
        ")->fetchAll();
    }
}

/**
 * Fetches recent email pending queue.
 */
function getEmailPendingQueue(int $limit = 50): array
{
    $db = getDB();
    try {
        return $db->query("
            SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
                   q.scheduled_at, q.created_at,
                   COALESCE(q.trigger_source,'cron') AS trigger_source,
                   COALESCE(q.rule_name, '') AS rule_name,
                   COALESCE(q.template_title_snapshot, t.title, '(deleted)') AS template_title,
                   COALESCE(q.course_date, a.appointment_date) AS course_date,
                   t.cc_emails, t.bcc_emails
            FROM   email_queue q
            LEFT   JOIN email_templates t ON t.id = q.template_id
            LEFT   JOIN appointments a    ON a.id = q.appointment_id
            WHERE  q.status = 'pending'
            ORDER  BY q.scheduled_at ASC
            LIMIT  $limit
        ")->fetchAll();
    } catch (Throwable $e) {
        return $db->query("
            SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
                   q.scheduled_at, q.created_at, 'cron' AS trigger_source,
                   '' AS rule_name,
                   COALESCE(t.title, '(deleted)') AS template_title,
                   NULL AS course_date,
                   t.cc_emails, t.bcc_emails
            FROM   email_queue q
            LEFT   JOIN email_templates t ON t.id = q.template_id
            WHERE  q.status = 'pending'
            ORDER  BY q.scheduled_at ASC
            LIMIT  $limit
        ")->fetchAll();
    }
}

/**
 * Fetches SMS templates with condition and queue stats.
 */
function getSmsTemplatesWithStats(string $categoryFilter = ''): array
{
    $db = getDB();
    if ($categoryFilter) {
        $tStmt = $db->prepare("
            SELECT t.*,
                   COUNT(DISTINCT c.id)                                        AS condition_count,
                   COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END) AS sent_count,
                   COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END) AS pending_count,
                   COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END) AS failed_count
            FROM sms_templates t
            LEFT JOIN sms_conditions c ON c.template_id = t.id
            LEFT JOIN sms_queue q      ON q.template_id = t.id
            WHERE t.category = ?
            GROUP BY t.id
            ORDER BY t.is_active DESC, t.name
        ");
        $tStmt->execute([$categoryFilter]);
        return $tStmt->fetchAll();
    } else {
        return $db->query("
            SELECT t.*,
                   COUNT(DISTINCT c.id)                                        AS condition_count,
                   COUNT(DISTINCT CASE WHEN q.status='sent'    THEN q.id END) AS sent_count,
                   COUNT(DISTINCT CASE WHEN q.status='pending' THEN q.id END) AS pending_count,
                   COUNT(DISTINCT CASE WHEN q.status='failed'  THEN q.id END) AS failed_count
            FROM sms_templates t
            LEFT JOIN sms_conditions c ON c.template_id = t.id
            LEFT JOIN sms_queue q      ON q.template_id = t.id
            GROUP BY t.id
            ORDER BY t.is_active DESC, t.name
        ")->fetchAll();
    }
}

/**
 * Fetches SMS pending list with joined data.
 */
function getSmsPendingList(int $limit = 50): array
{
    $db = getDB();
    try {
        return $db->query("
            SELECT q.*,
                   COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name,
                   COALESCE(q.rule_name, '') AS rule_name_col,
                   COALESCE(q.trigger_source, q.event_key, 'scheduled') AS src
            FROM sms_queue q
            LEFT JOIN sms_templates t ON t.id = q.template_id
            WHERE q.status = 'pending'
            ORDER BY q.scheduled_at ASC
            LIMIT $limit
        ")->fetchAll();
    } catch (Throwable $e) {
        return []; // Fallback or handle error
    }
}

/**
 * Fetches SMS sent list with joined data.
 */
function getSmsSentList(int $limit = 50): array
{
    $db = getDB();
    try {
        return $db->query("
            SELECT q.*,
                   COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name,
                   COALESCE(q.rule_name, '') AS rule_name_col,
                   COALESCE(q.trigger_source, q.event_key, 'scheduled') AS src
            FROM sms_queue q
            LEFT JOIN sms_templates t ON t.id = q.template_id
            WHERE q.status = 'sent'
            ORDER BY q.sent_at DESC
            LIMIT $limit
        ")->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Fetches SMS failed list with joined data.
 */
function getSmsFailedList(int $limit = 50): array
{
    $db = getDB();
    try {
        return $db->query("
            SELECT q.*,
                   COALESCE(q.template_name_snapshot, t.name, '(deleted)') AS template_name,
                   COALESCE(q.rule_name, '') AS rule_name_col
            FROM sms_queue q
            LEFT JOIN sms_templates t ON t.id = q.template_id
            WHERE q.status = 'failed'
            ORDER BY q.created_at DESC
            LIMIT $limit
        ")->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Fetches all email templates.
 */
function getEmailTemplates(): array
{
    return getDB()->query("SELECT * FROM email_templates ORDER BY title ASC")->fetchAll();
}

/**
 * Fetches all SMS templates.
 */
function getSmsTemplates(): array
{
    return getDB()->query("SELECT * FROM sms_templates ORDER BY title ASC")->fetchAll();
}

/**
 * Replaces placeholders in a template string with actual data from a lead/appointment row.
 */
function replaceVars(string $text, array $row, array $extraVars = []): string
{
    $courseType = trim($row['course_type'] ?? $row['appt_course_type'] ?? '');
    $courseName = trim($row['woo_product_name'] ?? '') ?: trim($row['course_name'] ?? '');
    $fullName   = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
    $preferredFirstName = explode(' ', trim($row['preferred_name'] ?? '') ?: trim($row['first_name'] ?? ''))[0] ?? '';
    
    $courseDate = '';
    if (!empty($row['appointment_date'])) {
        $ts = strtotime($row['appointment_date']);
        $courseDate = $ts ? date('d F, Y', $ts) : $row['appointment_date'];
    }
    
    $courseTime = '';
    if (!empty($row['appointment_time'])) {
        $ts = strtotime('1970-01-01 ' . $row['appointment_time']);
        $courseTime = $ts !== false ? date('g:i A', $ts) : $row['appointment_time'];
    }
    
    $courseLocation = trim($row['training_location'] ?? '');
    $courseAddress  = nl2br(htmlspecialchars(trim($row['training_address'] ?? '')));
    
    $vars = [
        '{{Name}}'               => $fullName,
        '{{Email}}'              => trim($row['email'] ?? ''),
        '{{Phone}}'              => trim($row['phone'] ?? ''),
        '{{CourseName}}'         => $courseName,
        '{{CourseType}}'         => $courseType,
        '{{CourseDate}}'         => $courseDate,
        '{{CourseTime}}'         => $courseTime,
        '{{CourseLocation}}'     => $courseLocation,
        '{{CourseAddress}}'      => $courseAddress,
        '{{AttendanceStatus}}'   => ucfirst(str_replace('-', ' ', trim($row['status'] ?? ''))),
        '{{AmountPaid}}'         => '£' . number_format((float) ($row['amount_paid'] ?? 0), 2),
        '{{PaymentMethod}}'      => trim($row['payment_method'] ?? ''),
        '{{Qualification}}'      => trim($row['qualification'] ?? ''),
        '{{PreferredFirstName}}' => $preferredFirstName,
        // Backward-compat aliases
        '{{PreferredName}}'      => $preferredFirstName,
        '{{Location}}'           => $courseLocation,
        '{{TrainingAddress}}'    => $courseAddress,
    ];
    
    if (!empty($extraVars)) {
        $vars = array_merge($vars, $extraVars);
    }
    
    return str_replace(array_keys($vars), array_values($vars), $text);
}

/**
 * Handles all logic for saving and testing email templates.
 */
function handleEmailTemplateEdit(int &$templateId, array $post, array $files, array $emailCfg): void
{
    $db = getDB();
    
    // ── POST: Send Now (Test Email) ──
    if (($post['action'] ?? '') === 'send_now' && $templateId > 0) {
        $stmt = $db->prepare("SELECT * FROM email_templates WHERE id=?");
        $stmt->execute([$templateId]);
        $tmpl = $stmt->fetch();
        if (!$tmpl) {
            setFlash('error', 'Template not found.');
            header('Location: email_template_edit.php?id=' . $templateId); exit;
        }
        
        $sendToEmail = trim($post['send_now_to'] ?? $tmpl['to_email'] ?? '');
        if (!$sendToEmail || !filter_var($sendToEmail, FILTER_VALIDATE_EMAIL)) {
            setFlash('error', 'Send Now requires a valid "To Email" address.');
            header('Location: email_template_edit.php?id=' . $templateId); exit;
        }
        
        $fromName  = $tmpl['from_name'] ?: ($emailCfg['sender_name'] ?? 'Excel Hearing');
        $fromEmail = $tmpl['from_email'] ?: ($emailCfg['sender_email'] ?? 'info@excelhearing.co.uk');
        $replyTo   = $tmpl['reply_to_email'] ?: $fromEmail;
        $subject   = $tmpl['subject'];
        $bodyHtml  = $tmpl['body_html'];
        
        // Resolve lead row for replacement
        $leadRow = null;
        try {
            $ls = $db->prepare("SELECT l.*, a.id AS appt_id, a.appointment_date, a.appointment_time, a.course_type AS appt_course_type, a.status, a.training_location, a.training_address, a.amount_paid, a.payment_method, a.woo_product_name, c.name AS course_name FROM leads l LEFT JOIN appointments a ON a.lead_id=l.id AND a.status!='cancelled' LEFT JOIN courses c ON c.id=a.course_id WHERE l.email=? ORDER BY a.appointment_date DESC LIMIT 1");
            $ls->execute([$sendToEmail]);
            $leadRow = $ls->fetch();
        } catch (Throwable $e) {}
        
        $extraVars = [];
        if ($leadRow) {
            $leadRow['course_type'] = $leadRow['appt_course_type'] ?? '';
            if (!empty($leadRow['appt_id'])) {
                try {
                    $attrStmt = $db->prepare("SELECT attr_key, attr_value FROM appointment_attributes WHERE appointment_id = ?");
                    $attrStmt->execute([$leadRow['appt_id']]);
                    foreach ($attrStmt->fetchAll() as $ar) {
                        $k = preg_replace('/^pa_/', '', $ar['attr_key']);
                        $k = str_replace(['-', '_', ' '], ' ', $k);
                        $tag = '{{Attr_' . str_replace(' ', '', ucwords(strtolower($k))) . '}}';
                        $extraVars[$tag] = $ar['attr_value'];
                    }
                } catch (Throwable $e) {}
            }
            $subject  = replaceVars($subject, $leadRow, $extraVars);
            $bodyHtml = replaceVars($bodyHtml, $leadRow, $extraVars);
            $tagNote  = ' (tags replaced)';
        } else {
            $tagNote  = ' (no match)';
        }
        
        $attachments = json_decode($tmpl['attachments'] ?? '[]', true) ?: [];
        $invoicePdfNote = '';
        if (!empty($tmpl['attach_invoice_pdf']) && $leadRow && !empty($leadRow['id'])) {
            require_once __DIR__ . '/../includes/invoice_pdf.php';
            $pdf = generateInvoicePdf($db, (int)$leadRow['id'], !empty($leadRow['appt_id']) ? (int)$leadRow['appt_id'] : null);
            if ($pdf['ok']) {
                $attachments[] = $pdf['filename'];
                $invoicePdfNote = ' [Invoice PDF attached]';
            } else {
                $invoicePdfNote = ' [Invoice PDF skipped: ' . $pdf['error'] . ']';
            }
        }
        
        $success = false;
        try {
            if (!empty($attachments)) {
                $boundary = 'b_' . md5(uniqid('', true));
                $headers  = implode("\r\n", ['MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="' . $boundary . '"', 'From: ' . $fromName . ' <' . $fromEmail . '>', 'Reply-To: ' . $replyTo, 'X-Mailer: PHP/' . PHP_VERSION]);
                $body     = '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($bodyHtml)) . "\r\n";
                foreach ($attachments as $filename) {
                    $fp = __DIR__ . '/../../frontend/uploads/email_attachments/' . basename($filename);
                    if (!file_exists($fp)) continue;
                    $body .= '--' . $boundary . "\r\nContent-Type: application/octet-stream; name=\"" . basename($filename) . "\"\r\nContent-Disposition: attachment; filename=\"" . basename($filename) . "\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode(file_get_contents($fp))) . "\r\n";
                }
                $body .= '--' . $boundary . '--';
                $success = mail($sendToEmail, $subject, $body, $headers);
            } else {
                $headers = implode("\r\n", ['MIME-Version: 1.0', 'Content-Type: text/html; charset=UTF-8', 'From: ' . $fromName . ' <' . $fromEmail . '>', 'Reply-To: ' . $replyTo, 'X-Mailer: PHP/' . PHP_VERSION]);
                $success = mail($sendToEmail, $subject, $bodyHtml, $headers);
            }
        } catch (Throwable $e) { $errMsg = $e->getMessage(); }
        
        if ($success) {
            setFlash('success', 'Email sent to ' . htmlspecialchars($sendToEmail) . $tagNote . $invoicePdfNote . '.');
        } else {
            setFlash('error', 'Send Now failed: ' . ($errMsg ?? 'mail() returned false') . $invoicePdfNote);
        }
        header('Location: email_template_edit.php?id=' . $templateId); exit;
    }
    
    // ── POST: Save Template ──
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($post['action'] ?? '') !== 'send_now') {
        $title      = trim($post['title'] ?? '');
        $subject    = trim($post['subject'] ?? '');
        $fromName   = $post['from_name'] ?? '';
        $fromEmail  = $post['from_email'] ?? '';
        $replyTo    = $post['reply_to_email'] ?? '';
        $toEmail    = $post['to_email'] ?? '';
        $bodyHtml   = $post['body_html'] ?? '';
        $isActive   = isset($post['is_active']) ? 1 : 0;
        $catPost    = in_array($post['category'] ?? '', ['forms', 'orders', 'schedule', 'shipping']) ? $post['category'] : 'orders';
        $rcvrType   = in_array($post['receiver_type'] ?? '', ['customer', 'other']) ? $post['receiver_type'] : 'customer';
        $rcvrOther  = json_encode(array_values(array_filter(array_map('trim', json_decode($post['receiver_other_emails'] ?? '[]', true) ?: []))));
        $ccEnabled  = isset($post['cc_enabled']) ? 1 : 0;
        $ccEmails   = json_encode(array_values(array_filter(array_map('trim', json_decode($post['cc_emails'] ?? '[]', true) ?: []))));
        $bccEnabled = isset($post['bcc_enabled']) ? 1 : 0;
        $bccEmails  = json_encode(array_values(array_filter(array_map('trim', json_decode($post['bcc_emails'] ?? '[]', true) ?: []))));
        $attInvPdf  = isset($post['attach_invoice_pdf']) ? 1 : 0;
        
        $errors = [];
        if (!$title)   $errors[] = 'Title is required.';
        if (!$subject) $errors[] = 'Subject is required.';
        
        if (!$errors) {
            $existingAttachments = [];
            if ($templateId) {
                $stmt = $db->prepare("SELECT attachments FROM email_templates WHERE id=?");
                $stmt->execute([$templateId]);
                $row = $stmt->fetch();
                $existingAttachments = json_decode($row['attachments'] ?? '[]', true) ?: [];
            }
            if (!empty($files['attachments']['name'][0])) {
                $uploadDir = __DIR__ . '/../../frontend/uploads/email_attachments/';
                if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
                foreach ($files['attachments']['name'] as $i => $origName) {
                    if ($files['attachments']['error'][$i] !== UPLOAD_ERR_OK) continue;
                    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                    if (!in_array($ext, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg', 'gif'])) continue;
                    $safeName = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $origName);
                    move_uploaded_file($files['attachments']['tmp_name'][$i], $uploadDir . $safeName);
                    $existingAttachments[] = $safeName;
                }
            }
            $attachmentsJson = !empty($existingAttachments) ? json_encode($existingAttachments) : null;
            
            if ($templateId) {
                $db->prepare("UPDATE email_templates SET category=?,title=?,subject=?,from_name=?,from_email=?,reply_to_email=?,to_email=?,body_html=?,attachments=?,is_active=?,receiver_type=?,receiver_other_emails=?,cc_enabled=?,cc_emails=?,bcc_enabled=?,bcc_emails=?,attach_invoice_pdf=?,updated_at=NOW() WHERE id=?")->execute([$catPost, $title, $subject, $fromName, $fromEmail, $replyTo, $toEmail ?: null, $bodyHtml, $attachmentsJson, $isActive, $rcvrType, $rcvrOther, $ccEnabled, $ccEmails, $bccEnabled, $bccEmails, $attInvPdf, $templateId]);
            } else {
                $db->prepare("INSERT INTO email_templates(category,title,subject,from_name,from_email,reply_to_email,to_email,body_html,attachments,is_active,receiver_type,receiver_other_emails,cc_enabled,cc_emails,bcc_enabled,bcc_emails,attach_invoice_pdf)VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([$catPost, $title, $subject, $fromName, $fromEmail, $replyTo, $toEmail ?: null, $bodyHtml, $attachmentsJson, $isActive, $rcvrType, $rcvrOther, $ccEnabled, $ccEmails, $bccEnabled, $bccEmails, $attInvPdf]);
                $templateId = (int)$db->lastInsertId();
            }
            
            // Sync conditions and back-queue
            $globalStatusPost = trim($post['cond_status'] ?? '');
            $courseTypesPost  = $post['cond_course_type'] ?? [];
            $daysBefore       = $post['cond_days'] ?? [];
            $sendTimes        = $post['cond_time'] ?? [];
            $directions       = $post['cond_direction'] ?? [];
            $isActives        = $post['cond_is_active'] ?? [];
            $specificDates    = $post['cond_specific_date'] ?? [];
            
            $sigOf = function (?string $st, ?string $ct, int $d, string $tm, string $dir, int $opl, int $ia, ?string $sd): string {
                return ($st ?? '') . '|' . ($ct ?? '') . '|' . $d . '|' . $tm . '|' . $dir . '|' . $opl . '|' . $ia . '|' . ($sd ?? '');
            };
            
            $existingStmt = $db->prepare("SELECT * FROM email_conditions WHERE template_id=?");
            $existingStmt->execute([$templateId]);
            $existingBySig = [];
            foreach ($existingStmt->fetchAll() as $exC) {
                $sig = $sigOf($exC['attendance_status'], $exC['course_type'], (int)$exC['days_after'], $exC['send_time'], $exC['direction'] ?? 'after', (int)($exC['send_once_per_lead'] ?? 0), (int)($exC['is_active'] ?? 1), $exC['specific_date'] ?? null);
                if (!isset($existingBySig[$sig])) $existingBySig[$sig] = $exC;
            }
            
            $keepIds = [];
            foreach ($courseTypesPost as $i => $ct) {
                $dir       = in_array($directions[$i] ?? '', ['after', 'before', 'today', 'immediate', 'on_date']) ? $directions[$i] : 'after';
                $cDays     = in_array($dir, ['immediate', 'today', 'on_date']) ? 0 : max(0, (int)($daysBefore[$i] ?? 0));
                $cTime     = ($dir === 'immediate') ? '00:00:00' : (preg_match('/^\d{2}:\d{2}$/', $sendTimes[$i] ?? '') ? $sendTimes[$i] . ':00' : '09:00:00');
                $ia        = ($isActives[$i] ?? '1') === '1' ? 1 : 0;
                $stClean   = $globalStatusPost ?: null;
                $ctClean   = trim($ct) ?: null;
                $sdClean   = ($dir === 'on_date' && !empty($specificDates[$i])) ? trim($specificDates[$i]) : null;
                $opl       = 0;
                
                $sig = $sigOf($stClean, $ctClean, $cDays, $cTime, $dir, $opl, $ia, $sdClean);
                if (isset($existingBySig[$sig])) {
                    $keepIds[(int)$existingBySig[$sig]['id']] = true;
                    unset($existingBySig[$sig]);
                } else {
                    $db->prepare("INSERT INTO email_conditions(template_id,attendance_status,course_type,days_after,send_time,direction,send_once_per_lead,is_active,specific_date)VALUES(?,?,?,?,?,?,?,?,?)")->execute([$templateId, $stClean, $ctClean, $cDays, $cTime, $dir, $opl, $ia, $sdClean]);
                    $keepIds[(int)$db->lastInsertId()] = true;
                }
            }
            
            if (!empty($existingBySig)) {
                $delIds = array_values(array_map(fn($r) => (int)$r['id'], $existingBySig));
                $delPh  = implode(',', array_fill(0, count($delIds), '?'));
                $db->prepare("DELETE FROM email_conditions WHERE template_id=? AND id IN ({$delPh})")->execute(array_merge([$templateId], $delIds));
            }
            
            // Back-queuing
            $hasLeadIdQCol = (bool)$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'lead_id'")->fetch();
            $hasTSCol      = (bool)$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'trigger_source'")->fetch();
            $hasTStCol     = (bool)$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'triggered_status'")->fetch();
            $hasCourseDateQ = (bool)$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'course_date'")->fetch();
            $hasCcQueueCol = (bool)$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'cc_emails'")->fetch();
            
            $newConds = $db->prepare("SELECT * FROM email_conditions WHERE template_id=? ORDER BY id");
            $newConds->execute([$templateId]);
            $queuedCount = 0;
            foreach ($newConds->fetchAll() as $cond) {
                if (isset($cond['is_active']) && $cond['is_active'] == 0) continue;
                $dir = $cond['direction'] ?? 'after';
                
                $dateCalc = "1=1"; $dateParams = [];
                if ($dir === 'before') { $dateCalc = "a.appointment_date > CURDATE()"; }
                elseif ($dir === 'today') { $dateCalc = "a.appointment_date = CURDATE()"; }
                elseif ($dir === 'on_date') {}
                elseif ($dir !== 'immediate') { $dateCalc = "a.appointment_date <= DATE_SUB(CURDATE(), INTERVAL ? DAY)"; $dateParams = [(int)$cond['days_after']]; }
                
                $notExists = "NOT EXISTS(SELECT 1 FROM email_queue eq WHERE eq.appointment_id=a.id AND eq.template_id=? AND eq.condition_id=? AND eq.status IN ('pending','sent'))";
                $neParams = [$templateId, (int)$cond['id']];
                
                $apptSql = "SELECT a.*, l.first_name, l.last_name, l.email, l.phone, l.qualification, l.preferred_name, c2.name AS course_name FROM appointments a JOIN leads l ON l.id = a.lead_id LEFT JOIN courses c2 ON c2.id = a.course_id WHERE l.email IS NOT NULL AND l.email <> '' AND {$dateCalc} AND {$notExists}";
                $apptParams = array_merge($dateParams, $neParams);
                if (!empty($cond['created_at'])) { $apptSql .= " AND a.created_at >= ?"; $apptParams[] = $cond['created_at']; }
                if ($cond['attendance_status']) { $apptSql .= ($catPost === 'shipping' ? " AND a.shipping_status=?" : " AND a.status=?"); $apptParams[] = $cond['attendance_status']; }
                if ($cond['course_type']) { $apptSql .= " AND a.course_type=?"; $apptParams[] = $cond['course_type']; }
                
                $apptStmt = $db->prepare($apptSql); $apptStmt->execute($apptParams);
                foreach ($apptStmt->fetchAll() as $appt) {
                    $qBody = replaceVars($bodyHtml, $appt);
                    $qSubject = replaceVars($subject, $appt);
                    if ($dir === 'immediate') $schedAt = date('Y-m-d H:i:s');
                    elseif ($dir === 'on_date') $schedAt = $cond['specific_date'] . ' ' . $cond['send_time'];
                    elseif ($dir === 'before') $schedAt = date('Y-m-d', strtotime($appt['appointment_date'] . ' -' . $cond['days_after'] . ' days')) . ' ' . $cond['send_time'];
                    elseif ($dir === 'after') $schedAt = date('Y-m-d', strtotime($appt['appointment_date'] . ' +' . $cond['days_after'] . ' days')) . ' ' . $cond['send_time'];
                    else $schedAt = $appt['appointment_date'] . ' ' . $cond['send_time'];
                    
                    $cols = ['template_id', 'appointment_id', 'condition_id', 'recipient_email', 'recipient_name', 'subject', 'body_html', 'status', 'scheduled_at'];
                    $vals = [$templateId, (int)$appt['id'], (int)$cond['id'], $toEmail ?: $appt['email'], trim($appt['first_name'] . ' ' . $appt['last_name']), $qSubject, $qBody, 'pending', $schedAt];
                    if ($hasLeadIdQCol) { $cols[] = 'lead_id'; $vals[] = (int)$appt['lead_id']; }
                    if ($hasTSCol) { $cols[] = 'trigger_source'; $vals[] = 'cron'; }
                    if ($hasTStCol) { $cols[] = 'triggered_status'; $vals[] = $appt['status']; }
                    if ($hasCourseDateQ) { $cols[] = 'course_date'; $vals[] = $appt['appointment_date']; }
                    if ($hasCcQueueCol) { if ($ccEnabled) { $cols[] = 'cc_emails'; $vals[] = $ccEmails; } if ($bccEnabled) { $cols[] = 'bcc_emails'; $vals[] = $bccEmails; } }
                    
                    $ph = implode(',', array_fill(0, count($vals), '?'));
                    $db->prepare("INSERT INTO email_queue (".implode(',',$cols).") VALUES ($ph)")->execute($vals);
                    $queuedCount++;
                }
            }
            
            $msg = $templateId ? 'Template saved.' : 'Template created.';
            if ($queuedCount > 0) $msg .= " {$queuedCount} lead(s) queued.";
            setFlash('success', $msg);
            header('Location: email_template_edit.php?id=' . $templateId); exit;
        }
        foreach ($errors as $e) setFlash('error', $e);
    }
}

/**
 * Handles all logic for saving and testing SMS templates.
 */
function handleSmsTemplateEdit(int &$templateId, array $post): void
{
    $db = getDB();
    require_once __DIR__ . '/../modules/sms/helpers.php';
    require_once __DIR__ . '/../modules/sms/SmsTemplateService.php';
    require_once __DIR__ . '/../modules/sms/SmsConditionService.php';
    require_once __DIR__ . '/../modules/sms/SmsService.php';
    
    $templateSvc  = new SmsTemplateService($db);
    $conditionSvc = new SmsConditionService($db);
    $smsSvc       = new SmsService();
    
    // ── POST: Send Now (Test SMS) ──
    if (($post['action'] ?? '') === 'send_now' && $templateId > 0) {
        $tmpl = $templateSvc->getById($templateId);
        if (!$tmpl) { setFlash('error', 'Template not found.'); header('Location: sms_template_edit.php?id=' . $templateId); exit; }
        
        $sendToPhoneRaw = trim($post['send_now_to'] ?? '');
        if (!$sendToPhoneRaw) { setFlash('error', 'Send Test requires a phone number.'); header('Location: sms_template_edit.php?id=' . $templateId); exit; }
        
        $phone = formatPhoneE164($sendToPhoneRaw);
        $leadRow = null;
        try {
            $ls = $db->prepare("SELECT l.*, a.id AS appt_id, a.appointment_date, a.course_type AS appt_course_type, a.status, a.training_location, a.training_address, a.amount_paid, a.payment_method, a.woo_product_name, c.name AS course_name FROM leads l LEFT JOIN appointments a ON a.lead_id = l.id AND a.status != 'cancelled' LEFT JOIN courses c ON c.id = a.course_id WHERE REPLACE(REPLACE(REPLACE(l.phone,' ',''),'-',''),'+','') LIKE ? ORDER BY a.appointment_date DESC LIMIT 1");
            $ls->execute(['%' . preg_replace('/[^\d]/', '', $phone) . '%']);
            $leadRow = $ls->fetch();
        } catch (Throwable $e) {}
        
        $body = $tmpl['body_text'];
        if ($leadRow) {
            $leadRow['course_type'] = $leadRow['appt_course_type'] ?? '';
            $body = smsReplaceVars($body, $leadRow);
            $note = ' (variables replaced)';
        } else {
            $note = ' (no matching lead — variables left as placeholders)';
        }
        
        if (!$smsSvc->isConfigured()) { setFlash('error', 'Brevo SMS API key is not configured.'); header('Location: sms_template_edit.php?id=' . $templateId); exit; }
        
        $senderName = substr($tmpl['sender_name'] ?? 'ExHearing', 0, 11);
        $result     = $smsSvc->send($phone, $body, $senderName);
        $recipientName = $leadRow ? trim(($leadRow['first_name'] ?? '') . ' ' . ($leadRow['last_name'] ?? '')) : '';
        
        try {
            $now = date('Y-m-d H:i:s');
            $db->prepare("INSERT INTO sms_queue (template_id, entity_type, lead_id, recipient_name, phone_number, rendered_message, sender_name, status, attempts, provider_message_id, error_message, trigger_source, rule_name, template_name_snapshot, scheduled_at, sent_at) VALUES (?,?,?,?,?,?,?,?,1,?,?,?,?,?,?,?)")->execute([$templateId, 'test', $leadRow ? (int)$leadRow['id'] : null, $recipientName ?: null, $phone, $body, $senderName, $result['success'] ? 'sent' : 'failed', $result['success'] ? ($result['message_id'] ?? null) : null, $result['success'] ? null : ($result['error'] ?? null), 'test', 'Test Send — ' . $tmpl['name'], $tmpl['name'], $now, $result['success'] ? $now : null]);
        } catch (Throwable $e) {}
        
        if ($result['success']) setFlash('success', 'Test SMS sent to ' . htmlspecialchars($phone) . $note . '.');
        else setFlash('error', 'Send Test failed: ' . htmlspecialchars($result['error']));
        
        header('Location: sms_template_edit.php?id=' . $templateId); exit;
    }
    
    // ── POST: Save Template ──
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($post['action'] ?? '') !== 'send_now') {
        $name     = trim($post['name'] ?? '');
        $sender   = trim($post['sender_name'] ?? 'ExHearing');
        $body     = trim($post['body_text'] ?? '');
        $isActive = isset($post['is_active']) ? 1 : 0;
        $cat      = in_array($post['category'] ?? '', ['forms', 'orders', 'schedule']) ? $post['category'] : 'orders';
        $rcvrType = in_array($post['receiver_type'] ?? '', ['customer', 'other']) ? $post['receiver_type'] : 'customer';
        $rcvrNums = json_encode(array_values(array_filter(array_map('trim', json_decode($post['receiver_other_numbers'] ?? '[]', true) ?: []))));
        
        $errors = [];
        if (!$name) $errors[] = 'Template name is required.';
        if (!$body) $errors[] = 'Message body is required.';
        
        if (!$errors) {
            $data = ['category' => $cat, 'name' => $name, 'body_text' => $body, 'sender_name' => substr($sender, 0, 11), 'is_active' => $isActive, 'receiver_type' => $rcvrType, 'receiver_other_numbers' => $rcvrNums];
            if ($templateId) $templateSvc->update($templateId, $data);
            else $templateId = $templateSvc->create($data);
            
            $globalStatus = trim($post['cond_status'] ?? '');
            $courseTypes  = $post['cond_course_type'] ?? [];
            $days         = $post['cond_days'] ?? [];
            $times        = $post['cond_time'] ?? [];
            $dirs         = $post['cond_direction'] ?? [];
            $iaList       = $post['cond_is_active'] ?? [];
            $dates        = $post['cond_specific_date'] ?? [];
            
            $condRows = [];
            foreach ($courseTypes as $i => $ct) {
                $condRows[] = ['attendance_status' => $globalStatus ?: null, 'course_type' => trim($ct) ?: null, 'days_after' => $days[$i] ?? 0, 'send_time' => $times[$i] ?? '09:00', 'direction' => $dirs[$i] ?? 'after', 'send_once_per_lead' => '0', 'is_active' => $iaList[$i] ?? '1', 'specific_date' => $dates[$i] ?? null];
            }
            $conditionSvc->syncConditions($templateId, $condRows);
            
            $queuedCount = 0;
            foreach ($conditionSvc->getConditions($templateId) as $c) {
                $queuedCount += $conditionSvc->backQueueForCondition($templateId, $c, $body, substr($sender, 0, 11));
            }
            
            $msg = $templateId ? 'SMS template saved.' : 'SMS template created.';
            if ($queuedCount > 0) $msg .= " {$queuedCount} recipient(s) queued.";
            setFlash('success', $msg);
            header('Location: sms_template_edit.php?id=' . $templateId); exit;
        }
        foreach ($errors as $e) setFlash('error', $e);
    }
}

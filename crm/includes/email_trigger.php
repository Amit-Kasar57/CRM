<?php
/**
 * Shared email-automation trigger helpers.
 * Include in appointment_view.php, appointments.php, and email_process.php.
 * Function-existence guard makes it safe to include multiple times.
 */

if (!function_exists('triggerEmailsOnStatusChange')) :

// ── Migration helper ──────────────────────────────────────────────────────────

function _ensureEmailQueueV2Cols(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    // email_queue: rule_name + template_title_snapshot (Req 3 & 4)
    if (!$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'rule_name'")->fetch()) {
        try { $db->exec("ALTER TABLE `email_queue` ADD COLUMN `rule_name` VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}
    }
    if (!$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'template_title_snapshot'")->fetch()) {
        try { $db->exec("ALTER TABLE `email_queue` ADD COLUMN `template_title_snapshot` VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}
    }

    // appointments: status_changed_at (Req 1 — forward-only cron scoping)
    if (!$db->query("SHOW COLUMNS FROM `appointments` LIKE 'status_changed_at'")->fetch()) {
        try { $db->exec("ALTER TABLE `appointments` ADD COLUMN `status_changed_at` DATETIME DEFAULT NULL"); } catch (Throwable $e) {}
    }

    // appointments: appointment_time (synced from WooCommerce order attributes)
    if (!$db->query("SHOW COLUMNS FROM `appointments` LIKE 'appointment_time'")->fetch()) {
        try { $db->exec("ALTER TABLE `appointments` ADD COLUMN `appointment_time` TIME DEFAULT NULL"); } catch (Throwable $e) {}
    }

    // email_queue: make template_id + condition_id nullable so SET NULL FKs work (Req 4)
    try { $db->exec("ALTER TABLE `email_queue` MODIFY COLUMN `template_id`  INT DEFAULT NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE `email_queue` MODIFY COLUMN `condition_id` INT DEFAULT NULL"); } catch (Throwable $e) {}
    // Make appointment_id nullable to support form-lead emails (no appointment required)
    try { $db->exec("ALTER TABLE `email_queue` MODIFY COLUMN `appointment_id` INT DEFAULT NULL"); } catch (Throwable $e) {}

    // Migrate CASCADE → SET NULL on email_queue FKs to email_templates + email_conditions (Req 4)
    try {
        $fks = $db->query("
            SELECT rc.CONSTRAINT_NAME, kcu.REFERENCED_TABLE_NAME, kcu.COLUMN_NAME
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc
            JOIN information_schema.KEY_COLUMN_USAGE kcu
                ON kcu.CONSTRAINT_NAME  = rc.CONSTRAINT_NAME
               AND kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE()
              AND rc.DELETE_RULE = 'CASCADE'
              AND kcu.TABLE_NAME = 'email_queue'
              AND kcu.REFERENCED_TABLE_NAME IN ('email_templates','email_conditions','appointments')
        ")->fetchAll();
        foreach ($fks as $fk) {
            $n = $fk['CONSTRAINT_NAME'];
            $r = $fk['REFERENCED_TABLE_NAME'];
            $c = $fk['COLUMN_NAME'];
            try {
                $db->exec("ALTER TABLE `email_queue` DROP FOREIGN KEY `{$n}`");
                $db->exec("ALTER TABLE `email_queue` ADD CONSTRAINT `{$n}`
                           FOREIGN KEY (`{$c}`) REFERENCES `{$r}`(`id`) ON DELETE SET NULL");
            } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {}
}

// ── Rule name helper ──────────────────────────────────────────────────────────

/**
 * Build a human-readable rule name that survives condition deletion.
 * Example: "Welcome Email — Immediately [Confirmed]"
 */
function emailRuleName(string $templateTitle, array $cond): string
{
    $dir  = $cond['direction'] ?? 'after';
    $n    = (int)($cond['days_after'] ?? 0);
    $time = date('g:i A', strtotime($cond['send_time'] ?? '09:00:00'));

    if ($dir === 'immediate') {
        $when = 'Immediately';
    } elseif ($dir === 'today') {
        $when = "On the day @ {$time}";
    } elseif ($dir === 'before') {
        $when = "{$n} day" . ($n !== 1 ? 's' : '') . " before @ {$time}";
    } elseif ($dir === 'on_date' && !empty($cond['specific_date'])) {
        $when = 'On ' . date('d F, Y', strtotime($cond['specific_date'])) . " @ {$time}";
    } else {
        $when = ($n === 0 ? 'Same day' : "{$n} day" . ($n !== 1 ? 's' : '') . ' after') . " @ {$time}";
    }

    $statusPart = !empty($cond['attendance_status'])
        ? ' [' . ucfirst(str_replace('-', ' ', $cond['attendance_status'])) . ']'
        : '';

    return $templateTitle . ' — ' . $when . $statusPart;
}

// ── Variable replacement ──────────────────────────────────────────────────────

if (!function_exists('woo_attr_key_to_var_tag')) {
    function woo_attr_key_to_var_tag(string $key): string
    {
        $key = preg_replace('/^pa_/', '', $key);
        $key = str_replace(['-', '_', ' '], ' ', $key);
        return '{{Attr_' . str_replace(' ', '', ucwords(strtolower($key))) . '}}';
    }
}

function emailReplaceVars(string $tmpl, array $row, string $status = '', array $extraVars = []): string
{
    $courseType         = trim($row['course_type'] ?? $row['appt_course_type'] ?? '');
    $courseName         = trim($row['woo_product_name'] ?? '') ?: trim($row['course_name'] ?? '');
    $fullName           = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
    $preferredFirstName = explode(' ', trim($row['preferred_name'] ?? '') ?: trim($row['first_name'] ?? ''))[0] ?? '';
    $courseDate         = '';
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
        '{{Name}}'                => $fullName,
        '{{Email}}'               => trim($row['email'] ?? ''),
        '{{Phone}}'               => trim($row['phone'] ?? ''),
        '{{CourseName}}'          => $courseName,
        '{{CourseType}}'          => $courseType,
        '{{CourseDate}}'          => $courseDate,
        '{{CourseTime}}'          => $courseTime,
        '{{CourseLocation}}'      => $courseLocation,
        '{{CourseAddress}}'       => $courseAddress,
        '{{AttendanceStatus}}'    => ucfirst(str_replace('-', ' ', trim($status ?: ($row['status'] ?? '')))),
        '{{AmountPaid}}'          => '£' . number_format((float)($row['amount_paid'] ?? 0), 2),
        '{{PaymentMethod}}'       => trim($row['payment_method'] ?? ''),
        '{{Qualification}}'       => trim($row['qualification'] ?? ''),
        '{{PreferredFirstName}}'  => $preferredFirstName,
        // Backward-compat aliases — old template content keeps working
        '{{PreferredName}}'       => $preferredFirstName,
        '{{Location}}'            => $courseLocation,
        '{{TrainingAddress}}'     => $courseAddress,
    ];
    // Merge dynamic product-attribute variables (e.g. {{Attr_TrainingVenue}})
    if (!empty($extraVars)) {
        $vars = array_merge($vars, $extraVars);
    }
    return str_replace(array_keys($vars), array_values($vars), $tmpl);
}

// ── Check what emails WOULD be sent for a status change (dry run) ─────────────

/**
 * Returns matching rules and existing pending emails for this appointment
 * WITHOUT actually queuing anything. Used by the UI to prompt the user.
 *
 * @return array{
 *   matching_rules: list<array{template_id:int,condition_id:int,template_title:string,rule_name:string}>,
 *   existing_pending: list<array{id:int,rule_name:string,template_title:string,triggered_status:string,scheduled_at:string}>
 * }
 */
function checkEmailsForStatusChange(
    PDO    $db,
    int    $apptId,
    string $newStatus
): array {
    $out = ['matching_rules' => [], 'existing_pending' => []];

    try {
        _ensureEmailQueueV2Cols($db);

        // Find existing pending emails for this appointment
        $pendingStmt = $db->prepare("
            SELECT q.id, COALESCE(q.rule_name, '') AS rule_name,
                   COALESCE(q.template_title_snapshot, t.title, '(unknown)') AS template_title,
                   COALESCE(q.triggered_status, '') AS triggered_status,
                   q.scheduled_at
            FROM   email_queue q
            LEFT   JOIN email_templates t ON t.id = q.template_id
            WHERE  q.appointment_id = ? AND q.status = 'pending'
            ORDER  BY q.created_at DESC
        ");
        $pendingStmt->execute([$apptId]);
        $out['existing_pending'] = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

        // Active conditions matching this status (schedule only — orders is now handled by checkEmailsForLeadStatusChange)
        $condStmt = $db->prepare("
            SELECT t.id    AS template_id, t.title, t.subject,
                   c.id   AS condition_id, c.attendance_status, c.course_type,
                   c.days_after, c.send_time, c.specific_date,
                   COALESCE(c.direction, 'after')        AS direction,
                   COALESCE(c.send_once_per_lead, 0)     AS send_once_per_lead
            FROM   email_templates t
            JOIN   email_conditions c ON c.template_id = t.id
            WHERE  t.is_active = 1
              AND  COALESCE(c.is_active, 1) = 1
              AND  COALESCE(t.category, 'orders') = 'schedule'
              AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
        ");
        $condStmt->execute([$newStatus]);
        $templates = $condStmt->fetchAll();
        if (!$templates) return $out;

        // Appointment row (for course_type filtering)
        $aStmt = $db->prepare("
            SELECT a.id, a.course_type AS appt_course_type, a.lead_id
            FROM   appointments a
            JOIN   leads l ON l.id = a.lead_id
            WHERE  a.id = ? AND l.email IS NOT NULL AND l.email <> ''
        ");
        $aStmt->execute([$apptId]);
        $apptRow = $aStmt->fetch();
        if (!$apptRow) return $out;

        foreach ($templates as $tmpl) {
            // Course-type filter
            if (!empty($tmpl['course_type']) && $tmpl['course_type'] !== $apptRow['appt_course_type'])
                continue;

            $ruleName = emailRuleName($tmpl['title'], $tmpl);

            $out['matching_rules'][] = [
                'template_id'    => (int)$tmpl['template_id'],
                'condition_id'   => (int)$tmpl['condition_id'],
                'template_title' => $tmpl['title'],
                'rule_name'      => $ruleName,
            ];
        }
    } catch (Throwable $e) {
        error_log('checkEmailsForStatusChange: ' . $e->getMessage());
    }

    return $out;
}

// ── Check lead email rules without queuing ───────────────────────────────────

function checkEmailsForLeadStatusChange(PDO $db, int $leadId, string $newStatus): array
{
    $out = ['matching_rules' => [], 'existing_pending' => []];
    try {
        _ensureEmailQueueV2Cols($db);

        $pendingStmt = $db->prepare("
            SELECT q.id, COALESCE(q.rule_name, '') AS rule_name,
                   COALESCE(q.template_title_snapshot, t.title, '(unknown)') AS template_title,
                   COALESCE(q.triggered_status, '') AS triggered_status,
                   q.scheduled_at
            FROM   email_queue q
            LEFT   JOIN email_templates t ON t.id = q.template_id
            WHERE  q.lead_id = ? AND q.appointment_id IS NULL AND q.status = 'pending'
            ORDER  BY q.created_at DESC
        ");
        $pendingStmt->execute([$leadId]);
        $out['existing_pending'] = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

        $condStmt = $db->prepare("
            SELECT t.id AS template_id, t.title, c.id AS condition_id,
                   c.attendance_status, c.days_after, c.send_time,
                   COALESCE(c.direction, 'immediate') AS direction
            FROM   email_templates t
            JOIN   email_conditions c ON c.template_id = t.id
            WHERE  t.is_active = 1
              AND  COALESCE(c.is_active, 1) = 1
              AND  COALESCE(t.category, 'orders') IN ('forms', 'orders')
              AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
        ");
        $condStmt->execute([$newStatus]);
        $templates = $condStmt->fetchAll();
        if (!$templates) return $out;

        $lStmt = $db->prepare("SELECT id FROM leads WHERE id = ? AND email IS NOT NULL AND email <> ''");
        $lStmt->execute([$leadId]);
        if (!$lStmt->fetch()) return $out;

        foreach ($templates as $tmpl) {
            $out['matching_rules'][] = [
                'template_id'    => (int)$tmpl['template_id'],
                'condition_id'   => (int)$tmpl['condition_id'],
                'template_title' => $tmpl['title'],
                'rule_name'      => emailRuleName($tmpl['title'], $tmpl),
            ];
        }
    } catch (Throwable $e) {
        error_log('checkEmailsForLeadStatusChange: ' . $e->getMessage());
    }
    return $out;
}

// ── Cancel specific pending emails ────────────────────────────────────────────

/**
 * Cancel (delete) pending emails by their queue IDs.
 * Only deletes emails with status='pending' for safety.
 *
 * @return int Number of cancelled emails
 */
function cancelPendingEmails(PDO $db, array $queueIds): int
{
    if (empty($queueIds)) return 0;

    $ids = array_map('intval', $queueIds);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    try {
        $stmt = $db->prepare("DELETE FROM email_queue WHERE id IN ({$placeholders}) AND status = 'pending'");
        $stmt->execute($ids);
        return $stmt->rowCount();
    } catch (Throwable $e) {
        error_log('cancelPendingEmails: ' . $e->getMessage());
        return 0;
    }
}

// ── Main trigger function ─────────────────────────────────────────────────────

/**
 * Fire email automation rules for a status change on an appointment.
 *
 * @param PDO    $db          Active database connection
 * @param int    $apptId      Appointment ID that was updated
 * @param string $newStatus   The new status value
 * @param bool   $forceResend Skip dedup check — admin confirmed resend
 *
 * @return array{queued:int, skipped_dupes:list<array{template_id:int,condition_id:int,template_title:string,rule_name:string}>}
 */
function triggerEmailsOnStatusChange(
    PDO    $db,
    int    $apptId,
    string $newStatus,
    bool   $forceResend = false
): array {
    $out = ['queued' => 0, 'skipped_dupes' => []];

    try {
        _ensureEmailQueueV2Cols($db);

        // Active conditions matching this status (NULL attendance_status = any)
        // Only fire schedule templates — orders templates are now handled by triggerEmailsOnLeadStatusChange
        $condStmt = $db->prepare("
            SELECT t.id    AS template_id, t.title, t.subject, t.from_name, t.from_email,
                   t.reply_to_email, t.body_html, t.attachments,
                   COALESCE(t.cc_enabled,0) AS cc_enabled, t.cc_emails,
                   COALESCE(t.bcc_enabled,0) AS bcc_enabled, t.bcc_emails,
                   c.id   AS condition_id, c.attendance_status, c.course_type,
                   c.days_after, c.send_time, c.specific_date,
                   COALESCE(c.created_at, '2000-01-01 00:00:00') AS condition_created_at,
                   COALESCE(c.direction, 'after')        AS direction,
                   COALESCE(c.send_once_per_lead, 0)     AS send_once_per_lead,
                   COALESCE(c.is_active, 1)              AS is_active
            FROM   email_templates t
            JOIN   email_conditions c ON c.template_id = t.id
            WHERE  t.is_active = 1
              AND  COALESCE(c.is_active, 1) = 1
              AND  COALESCE(t.category, 'orders') = 'schedule'
              AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
        ");
        $condStmt->execute([$newStatus]);
        $templates = $condStmt->fetchAll();
        if (!$templates) return $out;

        // Full appointment + lead + course row
        $aStmt = $db->prepare("
            SELECT a.id, a.appointment_date, a.course_type AS appt_course_type,
                   a.training_location, a.training_address, a.amount_paid, a.payment_method,
                   a.woo_product_name, a.lead_id, a.created_at AS appt_created_at,
                   a.appointment_time,
                   l.first_name, l.last_name, l.email, l.phone, l.qualification, l.preferred_name,
                   co.name AS course_name
            FROM   appointments a
            JOIN   leads l  ON l.id = a.lead_id
            LEFT   JOIN courses co ON co.id = a.course_id
            WHERE  a.id = ? AND l.email IS NOT NULL AND l.email <> ''
        ");
        $aStmt->execute([$apptId]);
        $apptRow = $aStmt->fetch();
        if (!$apptRow) return $out;

        // Load dynamic product-attribute variables for this appointment
        $extraVars = [];
        try {
            $attrStmt = $db->prepare(
                "SELECT attr_key, attr_value FROM appointment_attributes WHERE appointment_id = ?"
            );
            $attrStmt->execute([$apptId]);
            foreach ($attrStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $extraVars[woo_attr_key_to_var_tag($ar['attr_key'])] = $ar['attr_value'];
            }
        } catch (Throwable $e) {}

        foreach ($templates as $tmpl) {
            // Course-type filter
            if (!empty($tmpl['course_type']) && $tmpl['course_type'] !== $apptRow['appt_course_type'])
                continue;

            // NOTE: No forward-only scope here — when admin explicitly changes a
            // status, the email must fire regardless of when the appointment was
            // created.  The cron (email_process.php) still enforces forward-only
            // scoping to prevent mass-mailing historical leads automatically.

            $ruleName = emailRuleName($tmpl['title'], $tmpl);

            // Dedup check: one entry per (appointment + condition + triggered_status)
            $dupCheck = $db->prepare("
                SELECT 1 FROM email_queue
                WHERE appointment_id = ? AND condition_id = ? AND triggered_status = ?
                LIMIT 1
            ");
            $dupCheck->execute([$apptId, (int)$tmpl['condition_id'], $newStatus]);
            $isDup = (bool)$dupCheck->fetchColumn();

            if ($isDup && !$forceResend) {
                $out['skipped_dupes'][] = [
                    'template_id'    => (int)$tmpl['template_id'],
                    'condition_id'   => (int)$tmpl['condition_id'],
                    'template_title' => $tmpl['title'],
                    'rule_name'      => $ruleName,
                ];
                continue;
            }

            $direction = $tmpl['direction'] ?? 'after';
            $apptDate  = $apptRow['appointment_date'];
            $days      = (int)($tmpl['days_after'] ?? 0);
            $sendTime  = $tmpl['send_time'] ?: '09:00:00';
            if ($direction === 'immediate') {
                $schedAt = date('Y-m-d H:i:s');
            } elseif ($direction === 'on_date' && !empty($tmpl['specific_date'])) {
                $schedAt = $tmpl['specific_date'] . ' ' . $sendTime;
            } elseif ($direction === 'before') {
                $schedAt = date('Y-m-d', strtotime($apptDate . ' -' . $days . ' days')) . ' ' . $sendTime;
            } elseif ($direction === 'after') {
                $schedAt = date('Y-m-d', strtotime($apptDate . ' +' . $days . ' days')) . ' ' . $sendTime;
            } elseif ($direction === 'today') {
                $schedAt = $apptDate . ' ' . $sendTime;
            } else {
                $schedAt = date('Y-m-d H:i:s');
            }

            $recipientEmail = $apptRow['email'];
            $recipientName  = trim($apptRow['first_name'] . ' ' . $apptRow['last_name']);
            $apptRow['course_type'] = $apptRow['appt_course_type'];
            $body    = emailReplaceVars($tmpl['body_html'], $apptRow, $newStatus, $extraVars);
            $subject = emailReplaceVars($tmpl['subject'],   $apptRow, $newStatus, $extraVars);

            $ccEmails  = !empty($tmpl['cc_enabled'])  ? $tmpl['cc_emails']  : null;
            $bccEmails = !empty($tmpl['bcc_enabled']) ? $tmpl['bcc_emails'] : null;

            try {
                $db->prepare("
                    INSERT INTO email_queue
                        (template_id, appointment_id, condition_id, lead_id,
                         trigger_source, triggered_status, rule_name, template_title_snapshot,
                         recipient_email, recipient_name, subject, body_html,
                         status, scheduled_at, course_date,
                         cc_emails, bcc_emails)
                    VALUES (?, ?, ?, ?, 'status_change', ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?)
                ")->execute([
                    (int)$tmpl['template_id'],
                    $apptId,
                    (int)$tmpl['condition_id'],
                    (int)$apptRow['lead_id'],
                    $newStatus,
                    $ruleName,
                    $tmpl['title'],
                    $recipientEmail,
                    $recipientName,
                    $subject,
                    $body,
                    $schedAt,
                    $apptDate ?: null,
                    $ccEmails,
                    $bccEmails,
                ]);
                $out['queued']++;
            } catch (PDOException $qe) {
                error_log('email_trigger insert: ' . $qe->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('triggerEmailsOnStatusChange: ' . $e->getMessage());
    }

    return $out;
}

// ── Lead status-change trigger (forms category only) ─────────────────────────

/**
 * Fire form-category email automation rules when a lead's status changes.
 * Uses lead data directly — no appointment needed.
 *
 * @return array{queued:int, skipped_dupes:list<array{template_id:int,condition_id:int,template_title:string,rule_name:string}>}
 */
function triggerEmailsOnLeadStatusChange(
    PDO    $db,
    int    $leadId,
    string $newStatus,
    bool   $forceResend = false
): array {
    $out = ['queued' => 0, 'skipped_dupes' => []];

    try {
        _ensureEmailQueueV2Cols($db);

        // Templates in 'forms' and 'orders' categories — both use lead status as the trigger
        $condStmt = $db->prepare("
            SELECT t.id    AS template_id, t.title, t.subject, t.from_name, t.from_email,
                   t.reply_to_email, t.body_html, t.attachments,
                   COALESCE(t.cc_enabled,0) AS cc_enabled, t.cc_emails,
                   COALESCE(t.bcc_enabled,0) AS bcc_enabled, t.bcc_emails,
                   c.id   AS condition_id, c.attendance_status, c.course_type,
                   c.days_after, c.send_time, c.specific_date,
                   COALESCE(c.direction, 'immediate') AS direction,
                   COALESCE(c.send_once_per_lead, 0)  AS send_once_per_lead,
                   COALESCE(c.is_active, 1)            AS is_active
            FROM   email_templates t
            JOIN   email_conditions c ON c.template_id = t.id
            WHERE  t.is_active = 1
              AND  COALESCE(c.is_active, 1) = 1
              AND  COALESCE(t.category, 'orders') IN ('forms', 'orders')
              AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
        ");
        $condStmt->execute([$newStatus]);
        $templates = $condStmt->fetchAll();
        if (!$templates) return $out;

        // Lead row
        $lStmt = $db->prepare("SELECT * FROM leads WHERE id = ? AND email IS NOT NULL AND email <> ''");
        $lStmt->execute([$leadId]);
        $leadRow = $lStmt->fetch();
        if (!$leadRow) return $out;

        foreach ($templates as $tmpl) {
            $ruleName = emailRuleName($tmpl['title'], $tmpl);

            // Dedup: one entry per (lead + condition + triggered_status) with no appointment
            $dupCheck = $db->prepare("
                SELECT 1 FROM email_queue
                WHERE lead_id = ? AND condition_id = ? AND triggered_status = ? AND appointment_id IS NULL
                LIMIT 1
            ");
            $dupCheck->execute([$leadId, (int)$tmpl['condition_id'], $newStatus]);
            if ((bool)$dupCheck->fetchColumn() && !$forceResend) {
                $out['skipped_dupes'][] = [
                    'template_id'    => (int)$tmpl['template_id'],
                    'condition_id'   => (int)$tmpl['condition_id'],
                    'template_title' => $tmpl['title'],
                    'rule_name'      => $ruleName,
                ];
                continue;
            }

            $direction   = $tmpl['direction'] ?? 'immediate';
            $sendTime    = $tmpl['send_time'] ?: '09:00:00';
            $days        = (int)($tmpl['days_after'] ?? 0);
            // Anchor date: lead creation date (falls back to today if missing)
            $anchorDate  = !empty($leadRow['created_at'])
                ? date('Y-m-d', strtotime($leadRow['created_at']))
                : date('Y-m-d');

            if ($direction === 'immediate') {
                $schedAt = date('Y-m-d H:i:s');
            } elseif ($direction === 'on_date' && !empty($tmpl['specific_date'])) {
                $schedAt = $tmpl['specific_date'] . ' ' . $sendTime;
            } elseif ($direction === 'after') {
                // N days after lead submission
                $schedAt = date('Y-m-d', strtotime($anchorDate . ' +' . $days . ' days')) . ' ' . $sendTime;
            } elseif ($direction === 'today') {
                // Send on the submission day at the configured time
                $schedAt = $anchorDate . ' ' . $sendTime;
            } else {
                // 'before' has no meaningful course date for form leads — treat as submission day
                $schedAt = $anchorDate . ' ' . $sendTime;
            }

            $recipientEmail = $leadRow['email'];
            $recipientName  = trim(($leadRow['first_name'] ?? '') . ' ' . ($leadRow['last_name'] ?? ''));

            // Build data row from lead (no appointment context)
            $dataRow = [
                'first_name'        => $leadRow['first_name'] ?? '',
                'last_name'         => $leadRow['last_name'] ?? '',
                'email'             => $leadRow['email'] ?? '',
                'phone'             => $leadRow['phone'] ?? '',
                'preferred_name'    => $leadRow['preferred_name'] ?? '',
                'qualification'     => $leadRow['qualification'] ?? '',
                'course_type'       => '',
                'appointment_date'  => '',
                'appointment_time'  => '',
                'training_location' => '',
                'training_address'  => '',
                'amount_paid'       => 0,
                'payment_method'    => '',
                'woo_product_name'  => '',
                'course_name'       => '',
                'status'            => $newStatus,
            ];

            $body    = emailReplaceVars($tmpl['body_html'], $dataRow, $newStatus);
            $subject = emailReplaceVars($tmpl['subject'],   $dataRow, $newStatus);

            $ccEmails  = !empty($tmpl['cc_enabled'])  ? $tmpl['cc_emails']  : null;
            $bccEmails = !empty($tmpl['bcc_enabled']) ? $tmpl['bcc_emails'] : null;

            try {
                $db->prepare("
                    INSERT INTO email_queue
                        (template_id, appointment_id, condition_id, lead_id,
                         trigger_source, triggered_status, rule_name, template_title_snapshot,
                         recipient_email, recipient_name, subject, body_html,
                         status, scheduled_at,
                         cc_emails, bcc_emails)
                    VALUES (?, NULL, ?, ?, 'status_change', ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)
                ")->execute([
                    (int)$tmpl['template_id'],
                    (int)$tmpl['condition_id'],
                    $leadId,
                    $newStatus,
                    $ruleName,
                    $tmpl['title'],
                    $recipientEmail,
                    $recipientName,
                    $subject,
                    $body,
                    $schedAt,
                    $ccEmails,
                    $bccEmails,
                ]);
                $out['queued']++;
            } catch (PDOException $qe) {
                error_log('triggerEmailsOnLeadStatusChange insert: ' . $qe->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('triggerEmailsOnLeadStatusChange: ' . $e->getMessage());
    }

    return $out;
}

endif;

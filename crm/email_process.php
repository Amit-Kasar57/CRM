<?php
// ── Bootstrap ─────────────────────────────────────────────────────────────────
$isCli = php_sapi_name() === 'cli';
$isCron = isset($_GET['cron']); // URL-based cron call (Hostinger / cPanel)

// config.php must be loaded first in EVERY mode
require_once __DIR__ . '/config.php';
$emailCfg = require __DIR__ . '/config/email.php';
require_once __DIR__ . '/services/mailer.php';
require_once __DIR__ . '/includes/email_trigger.php'; // emailRuleName() for rule_name snapshots

if (!$isCli && !$isCron) {
  require_once __DIR__ . '/includes/layout.php';
  requireLogin();
  $currentUser = currentUser();
  if (($currentUser['role'] ?? '') !== 'admin') {
    header('Location: email_templates.php');
    exit;
  }
}

$db = getDB();

// ── Detect which optional columns exist (MySQL 5.7 safe) ──────────────────────
function columnExists(PDO $db, string $table, string $col): bool
{
  return (bool) $db->query("SHOW COLUMNS FROM `{$table}` LIKE '{$col}'")->fetch();
}

$hasDirection = columnExists($db, 'email_conditions', 'direction');
$hasTriggerSource = columnExists($db, 'email_queue', 'trigger_source');
$hasTriggeredStatus = columnExists($db, 'email_queue', 'triggered_status');
$hasLeadIdInQueue = columnExists($db, 'email_queue', 'lead_id');
$hasSendOncePerLead = columnExists($db, 'email_conditions', 'send_once_per_lead');
$hasRuleName = columnExists($db, 'email_queue', 'rule_name');
$hasTitleSnapshot = columnExists($db, 'email_queue', 'template_title_snapshot');
$hasCourseDate   = columnExists($db, 'email_queue', 'course_date');
$hasCCInQueue    = columnExists($db, 'email_queue', 'cc_emails');
$hasCCInTemplate = columnExists($db, 'email_templates', 'cc_enabled');

// ── Add missing columns once (silently, non-fatal) ────────────────────────────
if (!$hasDirection) {
  try {
    $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `direction`
      ENUM('after','before','today','immediate') NOT NULL DEFAULT 'after'");
    $hasDirection = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
try { $db->exec("ALTER TABLE `email_conditions` MODIFY COLUMN `direction` ENUM('after','before','today','immediate','on_date') NOT NULL DEFAULT 'after'"); } catch (Throwable $e) {}
try { $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `specific_date` DATE DEFAULT NULL"); } catch (Throwable $e) {}
try { $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1"); } catch (Throwable $e) {}
if (!$hasTriggerSource) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `trigger_source` VARCHAR(30) NOT NULL DEFAULT 'cron'");
    $hasTriggerSource = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasTriggeredStatus) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `triggered_status` VARCHAR(50) DEFAULT NULL");
    $hasTriggeredStatus = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasLeadIdInQueue) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `lead_id` INT DEFAULT NULL");
    $db->exec("ALTER TABLE `email_queue` ADD INDEX `idx_lead_id` (`lead_id`)");
    $db->exec("UPDATE email_queue eq JOIN appointments a ON a.id = eq.appointment_id SET eq.lead_id = a.lead_id WHERE eq.lead_id IS NULL");
    $hasLeadIdInQueue = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasSendOncePerLead) {
  try {
    $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `send_once_per_lead` TINYINT(1) NOT NULL DEFAULT 0");
    $hasSendOncePerLead = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasRuleName) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `rule_name` VARCHAR(255) DEFAULT NULL");
    $hasRuleName = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasTitleSnapshot) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `template_title_snapshot` VARCHAR(255) DEFAULT NULL");
    $hasTitleSnapshot = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasCourseDate) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `course_date` DATE NULL");
    // Back-fill existing rows from the appointments table
    $db->exec("UPDATE email_queue eq JOIN appointments a ON a.id = eq.appointment_id SET eq.course_date = a.appointment_date WHERE eq.course_date IS NULL");
    $hasCourseDate = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasCCInQueue) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `cc_emails` TEXT DEFAULT NULL");
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `bcc_emails` TEXT DEFAULT NULL");
    $hasCCInQueue = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}

// ── Retry / concurrency columns ───────────────────────────────────────────────
$hasAttempts = columnExists($db, 'email_queue', 'attempts');
$hasNextAttemptAt = columnExists($db, 'email_queue', 'next_attempt_at');
$hasLastError = columnExists($db, 'email_queue', 'last_error');
$hasProcessingStarted = columnExists($db, 'email_queue', 'processing_started_at');
$statusColInfo = $db->query("SHOW COLUMNS FROM `email_queue` LIKE 'status'")->fetch();
$hasProcessingStatus = $statusColInfo && strpos($statusColInfo['Type'] ?? '', 'processing') !== false;

if (!$hasAttempts) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `attempts` INT NOT NULL DEFAULT 0");
    $hasAttempts = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasNextAttemptAt) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `next_attempt_at` DATETIME NULL");
    $hasNextAttemptAt = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasLastError) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `last_error` TEXT NULL");
    $hasLastError = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasProcessingStarted) {
  try {
    $db->exec("ALTER TABLE `email_queue` ADD COLUMN `processing_started_at` DATETIME NULL");
    $hasProcessingStarted = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}
if (!$hasProcessingStatus) {
  try {
    $db->exec("ALTER TABLE `email_queue` MODIFY COLUMN `status` ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending'");
    $hasProcessingStatus = true;
  } catch (Throwable $e) {
    error_log('email_process migration: ' . $e->getMessage());
  }
}

// ── STEP 0 — Repair pending rows whose scheduled_at was set to today instead of
//            appointment_date ± days (bug present before 2026-04-27 fix). ──────
try {
  $db->exec("
    UPDATE email_queue q
    JOIN   email_conditions c  ON c.id  = q.condition_id
    JOIN   appointments     a  ON a.id  = q.appointment_id
    SET    q.scheduled_at = CONCAT(
             CASE c.direction
               WHEN 'before' THEN DATE_FORMAT(DATE_SUB(a.appointment_date, INTERVAL c.days_after DAY), '%Y-%m-%d')
               WHEN 'after'  THEN DATE_FORMAT(DATE_ADD(a.appointment_date, INTERVAL c.days_after DAY), '%Y-%m-%d')
               WHEN 'today'  THEN DATE_FORMAT(a.appointment_date, '%Y-%m-%d')
               ELSE DATE_FORMAT(q.scheduled_at, '%Y-%m-%d')
             END,
             ' ',
             COALESCE(NULLIF(c.send_time,''), '09:00:00')
           )
    WHERE  q.status = 'pending'
      AND  c.direction IN ('before','after','today')
  ");
} catch (Throwable $e) {
  error_log('[email_process] scheduled_at repair: ' . $e->getMessage());
}

$log = [];
$queued = 0;
$sent = 0;
$failed = 0;

$nowStr = date('Y-m-d H:i:s');
$curDateStr = date('Y-m-d');

// ── Variable replacement ───────────────────────────────────────────────────────
function replaceEmailVars(string $tmpl, array $row): string
{
  $courseType = trim($row['course_type'] ?? $row['appt_course_type'] ?? '');
  $courseName = trim($row['woo_product_name'] ?? '') ?: trim($row['course_name'] ?? '');
  $fullName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
  $preferredName = trim($row['preferred_name'] ?? '') ?: $fullName;
  $courseDate = '';
  if (!empty($row['appointment_date'])) {
    $ts = strtotime($row['appointment_date']);
    $courseDate = $ts ? date('d F, Y', $ts) : $row['appointment_date'];
  }
  $vars = [
    '{{Name}}' => $fullName,
    '{{Email}}' => trim($row['email'] ?? ''),
    '{{CourseName}}' => $courseName,
    '{{Location}}' => trim($row['training_location'] ?? ''),
    '{{CourseType}}' => $courseType,
    '{{AttendanceStatus}}' => ucfirst(str_replace('-', ' ', trim($row['status'] ?? ''))),
    '{{TrainingAddress}}' => nl2br(htmlspecialchars(trim($row['training_address'] ?? ''))),
    '{{CourseDate}}' => $courseDate,
    '{{AmountPaid}}' => '£' . number_format((float) ($row['amount_paid'] ?? 0), 2),
    '{{PaymentMethod}}' => trim($row['payment_method'] ?? ''),
    '{{Phone}}' => trim($row['phone'] ?? ''),
    '{{Qualification}}' => trim($row['qualification'] ?? ''),
    '{{PreferredName}}' => $preferredName,
  ];
  return str_replace(array_keys($vars), array_values($vars), $tmpl);
}

// ── Insert one email into the queue (column-aware) ────────────────────────────
function queueEmail(
  PDO $db,
  array $tmpl,
  array $appt,
  string $scheduledAt,
  string $src,
  string $status
): void {
  global $queued, $log, $hasTriggerSource, $hasTriggeredStatus, $hasLeadIdInQueue, $hasRuleName, $hasTitleSnapshot, $hasCourseDate, $hasCCInQueue;

  $recipientEmail = $appt['email'];
  $recipientName = trim($appt['first_name'] . ' ' . $appt['last_name']);
  $body = replaceEmailVars($tmpl['body_html'], $appt);
  $subject = replaceEmailVars($tmpl['subject'], $appt);

  try {
    $cols = ['template_id', 'appointment_id', 'condition_id', 'recipient_email', 'recipient_name', 'subject', 'body_html', 'scheduled_at'];
    $vals = [
      (int) $tmpl['template_id'],
      (int) $appt['id'],
      (int) $tmpl['condition_id'],
      $recipientEmail,
      $recipientName,
      $subject,
      $body,
      $scheduledAt,
    ];
    if ($hasLeadIdInQueue && isset($appt['lead_id'])) {
      $cols[] = 'lead_id';
      $vals[] = (int) $appt['lead_id'];
    }
    if ($hasTriggerSource) {
      $cols[] = 'trigger_source';
      $vals[] = $src;
    }
    if ($hasTriggeredStatus) {
      $cols[] = 'triggered_status';
      $vals[] = $status;
    }
    if ($hasRuleName) {
      $cols[] = 'rule_name';
      $vals[] = emailRuleName($tmpl['title'], $tmpl);
    }
    if ($hasTitleSnapshot) {
      $cols[] = 'template_title_snapshot';
      $vals[] = $tmpl['title'];
    }
    if ($hasCourseDate && !empty($appt['appointment_date'])) {
      $cols[] = 'course_date';
      $vals[] = $appt['appointment_date'];
    }
    if ($hasCCInQueue) {
      $cols[] = 'cc_emails';
      $vals[] = !empty($tmpl['cc_enabled']) ? $tmpl['cc_emails'] : null;
      $cols[] = 'bcc_emails';
      $vals[] = !empty($tmpl['bcc_enabled']) ? $tmpl['bcc_emails'] : null;
    }

    $ph = implode(',', array_fill(0, count($vals), '?'));
    $colStr = implode(',', $cols);
    $db->prepare("INSERT INTO email_queue ({$colStr},`status`) VALUES ({$ph},'pending')")->execute($vals);
  } catch (Throwable $e) {
    error_log('queueEmail error: ' . $e->getMessage());
    return;
  }

  $queued++;
  $log[] = [
    'type' => 'queued',
    'msg' =>
      "[{$src}] Queued: {$recipientName} <{$recipientEmail}>"
      . " — {$tmpl['title']} (send at {$scheduledAt})"
  ];
}

// ── Duplicate check (works with or without new columns) ───────────────────────
function alreadyQueued(
  PDO $db,
  int $apptId,
  int $leadId,
  int $tplId,
  int $condId,
  string $src,
  string $status,
  bool $sendOncePerLead = false
): bool {
  global $hasTriggerSource, $hasTriggeredStatus, $hasLeadIdInQueue;

  if ($sendOncePerLead && $hasLeadIdInQueue && $leadId > 0) {
    $s = $db->prepare("SELECT 1 FROM email_queue WHERE lead_id=? AND condition_id=? LIMIT 1");
    $s->execute([$leadId, $condId]);
    return (bool) $s->fetchColumn();
  }

  if ($hasTriggerSource && $hasTriggeredStatus && $src === 'status_change' && $status !== '') {
    $s = $db->prepare("SELECT 1 FROM email_queue
      WHERE appointment_id=? AND template_id=? AND condition_id=? AND triggered_status=? LIMIT 1");
    $s->execute([$apptId, $tplId, $condId, $status]);
  } else {
    $s = $db->prepare("SELECT 1 FROM email_queue
      WHERE appointment_id=? AND template_id=? AND condition_id=? LIMIT 1");
    $s->execute([$apptId, $tplId, $condId]);
  }
  return (bool) $s->fetchColumn();
}

// ═══════════════════════════════════════════════════════════════════════════════
// STEP 1 — Queue emails for matching appointments
// ═══════════════════════════════════════════════════════════════════════════════
$forceTemplateId = (int) ($_GET['force_template'] ?? 0);
$isForceSend = $forceTemplateId > 0;

// Build direction select — fall back to 'after' literal if column missing
$dirSelect = $hasDirection ? "COALESCE(c.direction,'after') AS direction" : "'after' AS direction";
$soplSelect = $hasSendOncePerLead ? "COALESCE(c.send_once_per_lead,0) AS send_once_per_lead" : "0 AS send_once_per_lead";
$ccTplSelect = $hasCCInTemplate
  ? "COALESCE(t.cc_enabled,0) AS cc_enabled, t.cc_emails, COALESCE(t.bcc_enabled,0) AS bcc_enabled, t.bcc_emails,"
  : "0 AS cc_enabled, NULL AS cc_emails, 0 AS bcc_enabled, NULL AS bcc_emails,";

$tq = "SELECT t.id AS template_id,
         t.title, t.subject, t.from_name, t.from_email, t.reply_to_email,
         t.body_html, t.attachments, t.category,
         {$ccTplSelect}
         c.id AS condition_id,
         c.attendance_status, c.course_type, c.days_after, c.send_time,
         c.created_at AS condition_created_at,
         c.specific_date,
         {$dirSelect},
         {$soplSelect}
       FROM email_templates t
       JOIN email_conditions c ON c.template_id = t.id
       WHERE t.is_active = 1
         AND COALESCE(c.is_active, 1) = 1";
$tp = [];
if ($isForceSend) {
  $tq .= " AND t.id=?";
  $tp[] = $forceTemplateId;
}

try {
  $tStmt = $db->prepare($tq);
  $tStmt->execute($tp);
  $templates = $tStmt->fetchAll();
} catch (Throwable $e) {
  $templates = [];
  $log[] = ['type' => 'failed', 'msg' => 'Could not load templates: ' . $e->getMessage()];
}

foreach ($templates as $tmpl) {
  $direction = $tmpl['direction'] ?? 'after';

  $isShipping = ($tmpl['category'] ?? '') === 'shipping';
  $sql = "SELECT a.id, a.appointment_date, a.course_type AS appt_course_type, a.status,
                 a.shipping_status, a.training_location, a.training_address,
                 a.amount_paid, a.payment_method,
                 a.woo_product_name, a.lead_id,
                 l.first_name, l.last_name, l.email, l.phone, l.qualification, l.preferred_name,
                 co.name AS course_name
          FROM   appointments a
          JOIN   leads l   ON l.id  = a.lead_id
          LEFT   JOIN courses co ON co.id = a.course_id
          WHERE  l.email IS NOT NULL AND l.email <> ''";
  $params = [];

  // Date filtering
  if ($isForceSend) {
    // no date filter
  } elseif ($direction === 'immediate') {
    // no date filter — status match is the trigger
  } elseif ($direction === 'today') {
    $sql .= " AND a.appointment_date = '{$curDateStr}'";
  } elseif ($direction === 'on_date') {
    // no date filter relative to curdate; specific_date is used for scheduling
  } elseif ($direction === 'before') {
    // Queue any future appointment; scheduled_at (= appt_date - N days) controls actual send time
    $sql .= " AND a.appointment_date > '{$curDateStr}'";
  } else {
    // after (default)
    $sql .= " AND a.appointment_date <= DATE_SUB('{$curDateStr}', INTERVAL ? DAY)";
    $params[] = (int) $tmpl['days_after'];
  }

  if ($tmpl['attendance_status']) {
    $isOrders = ($tmpl['category'] ?? '') === 'orders';
    if ($isShipping) {
      $sql .= " AND a.shipping_status=?";
    } elseif ($isOrders) {
      $sql .= " AND l.status=?";
    } else {
      $sql .= " AND a.status=?";
    }
    $params[] = $tmpl['attendance_status'];
  }
  if ($tmpl['course_type']) {
    $sql .= " AND a.course_type=?";
    $params[] = $tmpl['course_type'];
  }

  // Forward-only scope: a rule applies only to appointments that came into
  // existence at or after the rule's own creation timestamp. Skipped on force
  // send — that's an explicit admin override meant to ignore normal scoping.
  if (!$isForceSend && !empty($tmpl['condition_created_at'])) {
    $sql .= " AND a.created_at >= ?";
    $params[] = $tmpl['condition_created_at'];
  }

  // Duplicate guard — lead-level when send_once_per_lead, else appointment-level
  $sendOncePerLead = (bool) ($tmpl['send_once_per_lead'] ?? false);
  if ($sendOncePerLead && $hasLeadIdInQueue) {
    $sql .= " AND NOT EXISTS (SELECT 1 FROM email_queue eq WHERE eq.lead_id = l.id AND eq.condition_id = ?)";
    $params[] = (int) $tmpl['condition_id'];
  } else {
    $sql .= " AND NOT EXISTS (SELECT 1 FROM email_queue eq
      WHERE eq.appointment_id=a.id AND eq.template_id=? AND eq.condition_id=?)";
    $params[] = (int) $tmpl['template_id'];
    $params[] = (int) $tmpl['condition_id'];
  }

  try {
    $s = $db->prepare($sql);
    $s->execute($params);
    $appointments = $s->fetchAll();
  } catch (Throwable $e) {
    $log[] = ['type' => 'failed', 'msg' => 'Query error "' . $tmpl['title'] . '": ' . $e->getMessage()];
    continue;
  }

  foreach ($appointments as $appt) {
    $apptDate = $appt['appointment_date'];
    $days     = (int) $tmpl['days_after'];
    $sendTime = $tmpl['send_time'] ?: '09:00:00';
    if ($isForceSend || $direction === 'immediate') {
      $scheduledAt = date('Y-m-d H:i:s');
    } elseif ($direction === 'on_date' && !empty($tmpl['specific_date'])) {
      $scheduledAt = $tmpl['specific_date'] . ' ' . $sendTime;
    } elseif ($direction === 'before') {
      $scheduledAt = date('Y-m-d', strtotime($apptDate . ' -' . $days . ' days')) . ' ' . $sendTime;
    } elseif ($direction === 'after') {
      $scheduledAt = date('Y-m-d', strtotime($apptDate . ' +' . $days . ' days')) . ' ' . $sendTime;
    } elseif ($direction === 'today') {
      $scheduledAt = $apptDate . ' ' . $sendTime;
    } else {
      $scheduledAt = date('Y-m-d H:i:s');
    }
    queueEmail($db, $tmpl, $appt, $scheduledAt, 'cron', $isShipping ? ($appt['shipping_status'] ?? '') : $appt['status']);
  }
}

// ── STEP 1B removed: Logic now handled safely in STEP 1 using <= date logic ──

// ═══════════════════════════════════════════════════════════════════════════════
// STEP 2 — Send pending emails
// Cron: respects scheduled_at. Browser: sends all pending immediately.
// Failed sends retry up to 3 times with exponential back-off.
// ═══════════════════════════════════════════════════════════════════════════════

// Recover rows stuck in 'processing' for more than 30 minutes (e.g. crashed workers)
try {
  $db->exec("UPDATE email_queue SET status='pending', processing_started_at=NULL
             WHERE status='processing' AND processing_started_at < DATE_SUB('{$nowStr}', INTERVAL 30 MINUTE)");
} catch (Throwable $e) {
  error_log('[email_process] stuck-recovery: ' . $e->getMessage());
}

$scheduleFilter = ($isCli || $isCron) ? "AND q.scheduled_at <= '{$nowStr}'" : "";
$batchLimit = (int) ($emailCfg['batch_limit'] ?? 50);

$attachInvoiceCol = columnExists($db, 'email_templates', 'attach_invoice_pdf')
    ? "COALESCE(t.attach_invoice_pdf, 0) AS attach_invoice_pdf"
    : "0 AS attach_invoice_pdf";

try {
  $pending = $db->query("
    SELECT q.*, t.from_name, t.from_email, t.reply_to_email, t.attachments,
           {$attachInvoiceCol}
    FROM   email_queue q
    JOIN   email_templates t ON t.id = q.template_id
    LEFT JOIN appointments a ON a.id = q.appointment_id
    LEFT JOIN leads l ON l.id = q.lead_id
    WHERE  q.status = 'pending'
      AND  (q.next_attempt_at IS NULL OR q.next_attempt_at <= '{$nowStr}')
      AND  (a.id IS NULL OR a.archived IS NULL OR a.archived = 0)
      AND  (l.id IS NULL OR l.archived IS NULL OR l.archived = 0)
      {$scheduleFilter}
    ORDER  BY q.scheduled_at ASC
    LIMIT  {$batchLimit}
  ")->fetchAll();
} catch (Throwable $e) {
  $pending = [];
  $log[] = ['type' => 'failed', 'msg' => 'Could not load queue: ' . $e->getMessage()];
}

$smtpReuse = null; // SMTP connection reused across the whole batch

foreach ($pending as $item) {
  // ── Atomic claim — prevents duplicate sends if two cron processes overlap ──
  try {
    $claim = $db->prepare(
      "UPDATE email_queue SET status='processing', processing_started_at='{$nowStr}'
       WHERE id=? AND status='pending'"
    );
    $claim->execute([$item['id']]);
    if ($claim->rowCount() === 0)
      continue; // another process already claimed it
  } catch (Throwable $e) {
    // 'processing' not in ENUM yet (migration pending) — continue without claim
  }

  $fromName = $item['from_name'] ?: ($emailCfg['sender_name'] ?? 'Excel Hearing');
  $fromEmail = $item['from_email'] ?: ($emailCfg['sender_email'] ?? 'noreply@excelhearing.co.uk');
  $replyTo = $item['reply_to_email'] ?: $fromEmail;
  $toEmail = $item['recipient_email'];
  $toName = $item['recipient_name'] ?? '';
  $attempts = (int) ($item['attempts'] ?? 0) + 1;

  $attachments = json_decode($item['attachments'] ?? '[]', true) ?: [];
  $ccEmails    = json_decode($item['cc_emails']   ?? '[]', true) ?: [];
  $bccEmails   = json_decode($item['bcc_emails']  ?? '[]', true) ?: [];

  // Generate per-row invoice PDF if the template has the toggle enabled.
  if (!empty($item['attach_invoice_pdf'])) {
      require_once __DIR__ . '/includes/invoice_pdf.php';
      $pdf = generateInvoicePdfForRow($db, $item);
      if ($pdf['ok']) {
          $attachments[] = $pdf['filename'];
      } else {
          error_log('[invoice_pdf queue] queue#' . $item['id'] . ' — ' . $pdf['error']);
      }
  }

  $result = sendEmail(
    $toEmail,
    $item['subject'],
    $item['body_html'],
    $attachments,
    ['from_name' => $fromName, 'from_email' => $fromEmail, 'reply_to' => $replyTo, 'to_name' => $toName,
     'cc_emails' => $ccEmails, 'bcc_emails' => $bccEmails],
    $smtpReuse
  );

  // ── JSON audit log (auto-creates logs/ directory) ─────────────────────────
  $logDir = __DIR__ . '/logs';
  if (!is_dir($logDir))
    @mkdir($logDir, 0755, true);
  @file_put_contents(
    $logDir . '/email.log',
    json_encode([
      'time' => date('Y-m-d H:i:s'),
      'queue_id' => $item['id'],
      'lead_id' => $item['lead_id'] ?? null,
      'recipient' => $toEmail,
      'attempt' => $attempts,
      'status' => $result['success'] ? 'sent' : ($attempts >= 4 ? 'failed' : 'retry'),
      'error' => $result['success'] ? null : ($result['error'] ?: 'Unknown error'),
    ], JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND | LOCK_EX
  );

  if ($result['success']) {
    // ── Success ─────────────────────────────────────────────────────────────
    try {
      $db->prepare(
        "UPDATE email_queue SET status='sent', sent_at='{$nowStr}', attempts=?, last_error=NULL, processing_started_at=NULL WHERE id=?"
      )->execute([$attempts, $item['id']]);
    } catch (Throwable $e) {
      $db->prepare("UPDATE email_queue SET status='sent', sent_at='{$nowStr}' WHERE id=?")->execute([$item['id']]);
    }
    $sent++;
    $log[] = ['type' => 'sent', 'msg' => 'Sent to ' . $toName . ' <' . $toEmail . '> — ' . $item['subject']];

  } else {
    // ── Failure — retry with back-off or mark permanently failed ────────────
    $errMsg = $result['error'] ?: 'Unknown send error';
    $failed++;
    $log[] = ['type' => 'failed', 'msg' => 'FAILED (attempt ' . $attempts . '): ' . $toEmail . ' — ' . $errMsg];

    try {
      if ($attempts >= 4) {
        $db->prepare(
          "UPDATE email_queue SET status='failed', attempts=?, last_error=?, processing_started_at=NULL WHERE id=?"
        )->execute([$attempts, $errMsg, $item['id']]);
      } else {
        $retryMap = [1 => $emailCfg['retry_1'] ?? 5, 2 => $emailCfg['retry_2'] ?? 30, 3 => $emailCfg['retry_3'] ?? 120];
        $nextAt = date('Y-m-d H:i:s', strtotime('+' . ($retryMap[$attempts] ?? 120) . ' minutes'));
        $db->prepare(
          "UPDATE email_queue SET status='pending', attempts=?, next_attempt_at=?, last_error=?, processing_started_at=NULL WHERE id=?"
        )->execute([$attempts, $nextAt, $errMsg, $item['id']]);
      }
    } catch (Throwable $dbErr) {
      // Fallback for installs where new columns don't exist yet
      $db->prepare("UPDATE email_queue SET status='failed', error_message=? WHERE id=?")->execute([$errMsg, $item['id']]);
    }

    if ($attempts === 1) {
      error_log('[email_process] SMTP failure for ' . $toEmail . ': ' . $errMsg);
    }
  }
}
if ($smtpReuse) {
  try {
    $smtpReuse->smtpClose();
  } catch (Throwable $e) {
  }
}

// ── AJAX JSON output (called by "Run Processor Now" button) ──────────────────
if (!$isCli && isset($_GET['ajax'])) {
  // If nothing happened, also return queue status for debugging
  $queueDebug = [];
  try {
    $queueDebug = $db->query("
      SELECT q.id, q.status, q.scheduled_at, q.recipient_email,
             q.template_id, q.condition_id, q.created_at,
             t.title AS template_title
      FROM   email_queue q
      LEFT   JOIN email_templates t ON t.id = q.template_id
      WHERE  q.status = 'pending'
      ORDER  BY q.created_at DESC
      LIMIT  20
    ")->fetchAll();
  } catch (Throwable $e) {
  }

  header('Content-Type: application/json');
  echo json_encode([
    'queued' => $queued,
    'sent' => $sent,
    'failed' => $failed,
    'log' => $log,
    'queue_debug' => $queueDebug,
  ]);
  exit;
}

// ── CLI / URL-cron output ─────────────────────────────────────────────────────
if ($isCli || $isCron) {
  if ($isCli) {
    echo "Email Processor — " . date('Y-m-d H:i:s') . "\n";
    echo "Queued: $queued | Sent: $sent | Failed: $failed\n\n";
    foreach ($log as $e)
      echo '  [' . strtoupper($e['type']) . '] ' . $e['msg'] . "\n";
  }
  // URL cron: just exit silently (wget -O /dev/null discards output)
  exit(0);
}

// ── Browser output ────────────────────────────────────────────────────────────
renderHeader('Email Processor', 'email-automation');
?>
<style>
  .result-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(100px, 1fr));
    gap: 12px;
    margin-bottom: 16px
  }

  .result-stat {
    text-align: center;
    padding: 14px;
    border-radius: 10px
  }

  .result-stat .num {
    font-size: 32px;
    font-weight: 700;
    line-height: 1
  }

  .result-stat .lbl {
    font-size: 12px;
    margin-top: 4px
  }

  .log-entry {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 8px 12px;
    border-radius: 8px;
    margin-bottom: 6px;
    font-size: 13px
  }

  .log-entry.queued {
    background: #eff6ff
  }

  .log-entry.sent {
    background: #f0fdf4
  }

  .log-entry.failed {
    background: #fef2f2
  }

  .log-badge {
    font-size: 10px;
    font-weight: 700;
    padding: 2px 7px;
    border-radius: 5px;
    text-transform: uppercase;
    white-space: nowrap
  }

  .log-badge.queued {
    background: #dbeafe;
    color: #1d4ed8
  }

  .log-badge.sent {
    background: #dcfce7;
    color: #166534
  }

  .log-badge.failed {
    background: #fee2e2;
    color: #991b1b
  }
</style>
<div class="card">
  <div class="card-header">
    <span class="card-title">Email Processor — <?= date('d F, Y g:i A') ?></span>
    <a href="email_templates.php" class="btn btn-secondary btn-sm">← Back to Templates</a>
  </div>
  <div class="result-grid">
    <div class="result-stat" style="background:#eff6ff;border:1px solid #bfdbfe">
      <div class="num" style="color:#1d4ed8"><?= $queued ?></div>
      <div class="lbl" style="color:#1d4ed8">Queued</div>
    </div>
    <div class="result-stat" style="background:#f0fdf4;border:1px solid #bbf7d0">
      <div class="num" style="color:#166534"><?= $sent ?></div>
      <div class="lbl" style="color:#166534">Sent</div>
    </div>
    <div class="result-stat" style="background:#fef2f2;border:1px solid #fecaca">
      <div class="num" style="color:#991b1b"><?= $failed ?></div>
      <div class="lbl" style="color:#991b1b">Failed</div>
    </div>
    <div class="result-stat" style="background:var(--bg);border:1px solid var(--border)">
      <div class="num" style="color:var(--muted)"><?= count($pending) ?></div>
      <div class="lbl" style="color:var(--muted)">Processed</div>
    </div>
  </div>
  <?php if (empty($log)): ?>
    <div style="text-align:center;padding:32px;color:var(--muted)">
      <div style="font-size:40px;margin-bottom:12px">✓</div>
      <strong>Nothing to process.</strong><br>
      <span style="font-size:13px">No appointments matched active conditions, or all matching emails already
        queued.</span>
    </div>
  <?php else: ?>
    <div style="max-height:480px;overflow-y:auto">
      <?php foreach ($log as $entry): ?>
        <div class="log-entry <?= $entry['type'] ?>">
          <span class="log-badge <?= $entry['type'] ?>"><?= $entry['type'] ?></span>
          <span><?= htmlspecialchars($entry['msg']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <div style="margin-top:20px;padding-top:16px;border-top:1px solid var(--border);display:flex;gap:10px;flex-wrap:wrap">
    <a href="email_process.php" class="btn btn-primary">Run Again</a>
    <a href="email_templates.php" class="btn btn-secondary">Back to Templates</a>
  </div>
</div>
<?php if ($failed > 0): ?>
  <div class="card" style="margin-top:16px;border:1px solid #fecaca">
    <div class="card-header"><span class="card-title" style="color:var(--danger)">Sending Failures</span></div>
    <p style="font-size:13px;color:var(--slate);line-height:1.7">
      <?= $failed ?> email(s) failed. Check that PHP <code>mail()</code> is enabled, or configure an SMTP relay.
      Failed entries stay with <code>status='failed'</code> — clear them from the <a href="email_templates.php">Email
        Automation</a> page.
    </p>
  </div>
<?php endif; ?>
<?php renderFooter(); ?>

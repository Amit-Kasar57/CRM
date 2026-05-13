<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db = getDB();
$currentUser = currentUser();
$isAdmin = ($currentUser['role'] ?? '') === 'admin';

// Auto-create tables on first run (complete schema — mirrors database.sql)
$db->exec("CREATE TABLE IF NOT EXISTS `email_templates` (
  `id`             INT AUTO_INCREMENT PRIMARY KEY,
  `title`          VARCHAR(255)  NOT NULL,
  `subject`        VARCHAR(500)  NOT NULL DEFAULT '',
  `from_name`      VARCHAR(255)  DEFAULT NULL,
  `from_email`     VARCHAR(255)  DEFAULT NULL,
  `reply_to_email` VARCHAR(255)  DEFAULT NULL,
  `to_email`       VARCHAR(255)  DEFAULT NULL,
  `body_html`      LONGTEXT      DEFAULT NULL,
  `attachments`    JSON          DEFAULT NULL,
  `is_active`      TINYINT(1)    NOT NULL DEFAULT 1,
  `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Migrate existing email_templates table: add to_email if missing
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'to_email'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `to_email` VARCHAR(255) DEFAULT NULL AFTER `reply_to_email`"); } catch (Throwable $e) {}
}
// Migrate: add category column for template classification (forms / orders / schedule)
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'category'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `category` VARCHAR(20) NOT NULL DEFAULT 'orders' AFTER `id`"); } catch (Throwable $e) {}
}
// Migrate: receiver configuration columns
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'receiver_type'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `receiver_type` VARCHAR(20) NOT NULL DEFAULT 'customer'"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'receiver_other_emails'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `receiver_other_emails` TEXT DEFAULT NULL"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'cc_enabled'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `cc_enabled` TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'cc_emails'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `cc_emails` TEXT DEFAULT NULL"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'bcc_enabled'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `bcc_enabled` TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'bcc_emails'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `bcc_emails` TEXT DEFAULT NULL"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_templates` LIKE 'attach_invoice_pdf'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_templates` ADD COLUMN `attach_invoice_pdf` TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
}

$db->exec("CREATE TABLE IF NOT EXISTS `email_conditions` (
  `id`                 INT AUTO_INCREMENT PRIMARY KEY,
  `template_id`        INT          NOT NULL,
  `attendance_status`  VARCHAR(50)  DEFAULT NULL,
  `course_type`        VARCHAR(100) DEFAULT NULL,
  `days_after`         INT          NOT NULL DEFAULT 0,
  `send_time`          TIME         NOT NULL DEFAULT '09:00:00',
  `direction`          ENUM('after','before','today','immediate','on_date') NOT NULL DEFAULT 'after',
  `specific_date`      DATE         DEFAULT NULL,
  `send_once_per_lead` TINYINT(1)   NOT NULL DEFAULT 0,
  `is_active`          TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_econd_tmpl` FOREIGN KEY (`template_id`) REFERENCES `email_templates`(`id`) ON DELETE CASCADE,
  INDEX `idx_template_id` (`template_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Migrate existing email_conditions: add any missing columns
try { $db->exec("ALTER TABLE `email_conditions` MODIFY COLUMN `direction` ENUM('after','before','today','immediate','on_date') NOT NULL DEFAULT 'after'"); } catch (Throwable $e) {}
if (!$db->query("SHOW COLUMNS FROM `email_conditions` LIKE 'direction'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `direction` ENUM('after','before','today','immediate','on_date') NOT NULL DEFAULT 'after'"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_conditions` LIKE 'specific_date'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `specific_date` DATE DEFAULT NULL"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_conditions` LIKE 'send_once_per_lead'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `send_once_per_lead` TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_conditions` LIKE 'is_active'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_conditions` LIKE 'created_at'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_conditions` ADD COLUMN `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP"); } catch (Throwable $e) {}
}

$db->exec("CREATE TABLE IF NOT EXISTS `email_queue` (
  `id`                    INT AUTO_INCREMENT PRIMARY KEY,
  `template_id`           INT          NOT NULL,
  `appointment_id`        INT          NOT NULL,
  `condition_id`          INT          NOT NULL,
  `lead_id`               INT          DEFAULT NULL,
  `trigger_source`        VARCHAR(30)  NOT NULL DEFAULT 'cron',
  `triggered_status`      VARCHAR(50)  DEFAULT NULL,
  `recipient_email`       VARCHAR(255) NOT NULL,
  `recipient_name`        VARCHAR(255) DEFAULT NULL,
  `subject`               VARCHAR(500) NOT NULL DEFAULT '',
  `body_html`             LONGTEXT     NOT NULL,
  `status`                ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
  `attempts`              INT          NOT NULL DEFAULT 0,
  `next_attempt_at`       DATETIME     DEFAULT NULL,
  `last_error`            TEXT         DEFAULT NULL,
  `processing_started_at` DATETIME     DEFAULT NULL,
  `error_message`         TEXT         DEFAULT NULL,
  `scheduled_at`          DATETIME     NOT NULL,
  `sent_at`               DATETIME     DEFAULT NULL,
  `created_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_eq_tmpl` FOREIGN KEY (`template_id`)    REFERENCES `email_templates`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_eq_appt` FOREIGN KEY (`appointment_id`) REFERENCES `appointments`(`id`)     ON DELETE CASCADE,
  CONSTRAINT `fk_eq_cond` FOREIGN KEY (`condition_id`)   REFERENCES `email_conditions`(`id`) ON DELETE CASCADE,
  INDEX `idx_status`       (`status`),
  INDEX `idx_scheduled_at` (`scheduled_at`),
  INDEX `idx_appt_id`      (`appointment_id`),
  INDEX `idx_lead_id`      (`lead_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Handle delete
if (isset($_GET['delete']) && $isAdmin) {
  $db->prepare("DELETE FROM email_templates WHERE id=?")->execute([(int) $_GET['delete']]);
  setFlash('success', 'Email template deleted.');
  header('Location: email_templates.php');
  exit;
}

// Handle toggle active
if (isset($_GET['toggle']) && $isAdmin) {
  $db->prepare("UPDATE email_templates SET is_active = 1 - is_active WHERE id=?")->execute([(int) $_GET['toggle']]);
  header('Location: email_templates.php');
  exit;
}

// Handle export
if (isset($_GET['export']) && $isAdmin) {
  $tId  = (int)$_GET['export'];
  $tmpl = $db->prepare("SELECT * FROM email_templates WHERE id=?");
  $tmpl->execute([$tId]);
  $tmpl = $tmpl->fetch();
  if ($tmpl) {
    $cStmt = $db->prepare("SELECT * FROM email_conditions WHERE template_id=? ORDER BY id");
    $cStmt->execute([$tId]);
    $exportData = [
      'type'        => 'email_template',
      'version'     => '1.0',
      'exported_at' => date('c'),
      'template'    => [
        'category'       => $tmpl['category'] ?? 'orders',
        'title'          => $tmpl['title'],
        'subject'        => $tmpl['subject'],
        'from_name'      => $tmpl['from_name'],
        'from_email'     => $tmpl['from_email'],
        'reply_to_email' => $tmpl['reply_to_email'],
        'to_email'       => $tmpl['to_email'],
        'body_html'      => $tmpl['body_html'],
        'attachments'    => $tmpl['attachments'],
        'is_active'      => (int)$tmpl['is_active'],
      ],
      'conditions'  => array_map(function ($c) {
        return [
          'attendance_status'  => $c['attendance_status'],
          'course_type'        => $c['course_type'],
          'days_after'         => (int)$c['days_after'],
          'send_time'          => $c['send_time'],
          'direction'          => $c['direction'],
          'specific_date'      => $c['specific_date'],
          'send_once_per_lead' => (int)$c['send_once_per_lead'],
          'is_active'          => (int)$c['is_active'],
        ];
      }, $cStmt->fetchAll()),
    ];
    $filename = 'email-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($tmpl['title'])) . '-' . date('Ymd') . '.json';
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
  }
  setFlash('error', 'Template not found.');
  header('Location: email_templates.php');
  exit;
}

// Handle import
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_template']) && $isAdmin) {
  if (empty($_FILES['import_file']['tmp_name'])) {
    setFlash('error', 'No file uploaded.');
  } else {
    $raw  = file_get_contents($_FILES['import_file']['tmp_name']);
    $data = json_decode($raw, true);
    if (!$data || ($data['type'] ?? '') !== 'email_template') {
      setFlash('error', 'Invalid file — please upload an email template export (.json).');
    } else {
      $t = $data['template'] ?? [];
      $attachments = isset($t['attachments'])
        ? (is_string($t['attachments']) ? $t['attachments'] : json_encode($t['attachments']))
        : null;
      $importCat = in_array($t['category'] ?? '', ['forms', 'orders', 'schedule', 'shipping']) ? $t['category'] : 'orders';
      $stmt = $db->prepare("INSERT INTO email_templates (category, title, subject, from_name, from_email, reply_to_email, to_email, body_html, attachments, is_active) VALUES (?,?,?,?,?,?,?,?,?,?)");
      $stmt->execute([
        $importCat,
        ($t['title'] ?? 'Imported Template') . ' (imported)',
        $t['subject'] ?? '',
        $t['from_name'] ?? null,
        $t['from_email'] ?? null,
        $t['reply_to_email'] ?? null,
        $t['to_email'] ?? null,
        $t['body_html'] ?? '',
        $attachments,
        (int)($t['is_active'] ?? 1),
      ]);
      $newId = (int)$db->lastInsertId();
      foreach (($data['conditions'] ?? []) as $c) {
        $db->prepare("INSERT INTO email_conditions (template_id, attendance_status, course_type, days_after, send_time, direction, specific_date, send_once_per_lead, is_active) VALUES (?,?,?,?,?,?,?,?,?)")->execute([
          $newId,
          $c['attendance_status'] ?? null,
          $c['course_type'] ?? null,
          (int)($c['days_after'] ?? 0),
          $c['send_time'] ?? '09:00:00',
          $c['direction'] ?? 'after',
          $c['specific_date'] ?? null,
          (int)($c['send_once_per_lead'] ?? 0),
          (int)($c['is_active'] ?? 1),
        ]);
      }
      setFlash('success', 'Template imported successfully.');
      header('Location: email_templates.php#templates');
      exit;
    }
  }
  header('Location: email_templates.php#templates');
  exit;
}

// Handle clear failed queue entries
if (isset($_POST['clear_failed']) && $isAdmin) {
  $db->exec("DELETE FROM email_queue WHERE status='failed'");
  setFlash('success', 'Failed queue entries cleared.');
  header('Location: email_templates.php');
  exit;
}

// Email preview AJAX endpoint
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
      echo json_encode(['body_html' => '', 'subject' => 'Error: ' . $e->getMessage(), 'recipient_name' => '', 'recipient_email' => '']);
    }
  } else {
    echo json_encode(['body_html' => '', 'subject' => 'Invalid ID', 'recipient_name' => '', 'recipient_email' => '']);
  }
  exit;
}

// Handle clear sent history (Req 4 — admin manual clear only)
if (isset($_POST['clear_sent']) && $isAdmin) {
  $db->exec("DELETE FROM email_queue WHERE status='sent'");
  setFlash('success', 'Sent history cleared.');
  header('Location: email_templates.php#sent');
  exit;
}

// Handle cancel individual pending queue item (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_queue_item']) && $isAdmin) {
  $queueId = (int)($_POST['queue_id'] ?? 0);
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
  setFlash('success', $cancelled ? 'Scheduled email cancelled.' : 'Email not found or already sent.');
  header('Location: email_templates.php#pending');
  exit;
}

// Req 3 & 4: Add rule_name + template_title_snapshot to email_queue if missing
if (!$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'rule_name'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_queue` ADD COLUMN `rule_name` VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}
}
if (!$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'template_title_snapshot'")->fetch()) {
  try { $db->exec("ALTER TABLE `email_queue` ADD COLUMN `template_title_snapshot` VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}
}

// Req 1: status_changed_at on appointments
if (!$db->query("SHOW COLUMNS FROM `appointments` LIKE 'status_changed_at'")->fetch()) {
  try { $db->exec("ALTER TABLE `appointments` ADD COLUMN `status_changed_at` DATETIME DEFAULT NULL"); } catch (Throwable $e) {}
}

// Req 4: Make template_id + condition_id nullable, then migrate CASCADE FKs to SET NULL
try { $db->exec("ALTER TABLE `email_queue` MODIFY COLUMN `template_id`  INT DEFAULT NULL"); } catch (Throwable $e) {}
try { $db->exec("ALTER TABLE `email_queue` MODIFY COLUMN `condition_id` INT DEFAULT NULL"); } catch (Throwable $e) {}
try {
  $cascadeFks = $db->query("
    SELECT rc.CONSTRAINT_NAME, kcu.REFERENCED_TABLE_NAME, kcu.COLUMN_NAME
    FROM information_schema.REFERENTIAL_CONSTRAINTS rc
    JOIN information_schema.KEY_COLUMN_USAGE kcu
        ON kcu.CONSTRAINT_NAME   = rc.CONSTRAINT_NAME
       AND kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
    WHERE rc.CONSTRAINT_SCHEMA = DATABASE()
      AND rc.DELETE_RULE = 'CASCADE'
      AND kcu.TABLE_NAME = 'email_queue'
      AND kcu.REFERENCED_TABLE_NAME IN ('email_templates','email_conditions')
  ")->fetchAll();
  foreach ($cascadeFks as $fk) {
    $n = $fk['CONSTRAINT_NAME'];
    $r = $fk['REFERENCED_TABLE_NAME'];
    $c = $fk['COLUMN_NAME'];
    try {
      $db->exec("ALTER TABLE `email_queue` DROP FOREIGN KEY `{$n}`");
      $db->exec("ALTER TABLE `email_queue` ADD CONSTRAINT `{$n}` FOREIGN KEY (`{$c}`) REFERENCES `{$r}`(`id`) ON DELETE SET NULL");
    } catch (Throwable $e) {}
  }
} catch (Throwable $e) {}



// Templates with condition count and queue stats
$categoryFilter = '';
if (!empty($_GET['cat']) && in_array($_GET['cat'], ['forms', 'orders', 'schedule', 'shipping'])) {
  $categoryFilter = $_GET['cat'];
}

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
  $templates = $tStmt->fetchAll();
} else {
  $templates = $db->query("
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

$queueStats = $db->query("
    SELECT
      COUNT(CASE WHEN status='pending' THEN 1 END) AS pending,
      COUNT(CASE WHEN status='sent'    THEN 1 END) AS sent,
      COUNT(CASE WHEN status='failed'  THEN 1 END) AS failed
    FROM email_queue
")->fetch();

// Sent history (last 50) — LEFT JOIN so records survive template deletion (Req 4)
try {
  $sentHistory = $db->query("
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
      LIMIT  50
  ")->fetchAll();
} catch (Throwable $e) {
  $sentHistory = $db->query("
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
      LIMIT  50
  ")->fetchAll();
}

// Pending queue — LEFT JOIN so records survive template deletion (Req 4)
try {
  $pendingHistory = $db->query("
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
      LIMIT  50
  ")->fetchAll();
} catch (Throwable $e) {
  $pendingHistory = $db->query("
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
      LIMIT  50
  ")->fetchAll();
}

renderHeader('Email Automation', 'email-automation',
    '<a href="email_config.php" class="btn btn-secondary btn-sm" style="display:inline-flex;align-items:center;gap:6px">⚙️ Configuration Settings</a>'
);
?>

<style>
  .email-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 14px;
    margin-bottom: 24px;
  }

  .email-stat {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 16px 18px;
  }

  .email-stat .num {
    font-size: 28px;
    font-weight: 700;
    color: var(--navy);
    line-height: 1;
  }

  .email-stat .lbl {
    font-size: 12px;
    color: var(--muted);
    margin-top: 4px;
  }

  .template-row-conditions {
    font-size: 12px;
    color: var(--muted);
    margin-top: 2px;
  }

  .badge-active {
    background: #d1fae5;
    color: #065f46;
    border: 1px solid #6ee7b7;
  }

  .badge-inactive {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fca5a5;
  }

  .tab-stat {
    cursor: pointer;
    transition: all .15s;
    position: relative;
  }
  .tab-stat:hover {
    border-color: var(--teal, #0d9488);
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
    transform: translateY(-1px);
  }
  .tab-stat.active {
    border-color: var(--teal, #0d9488) !important;
    box-shadow: 0 0 0 2px rgba(13,148,136,0.15);
  }
  .tab-stat.active::after {
    content: '';
    display: block;
    height: 3px;
    background: var(--teal, #0d9488);
    border-radius: 2px;
    margin-top: 8px;
  }
</style>

<!-- Tab Nav (the 4 stat boxes become tab buttons) -->
<div class="email-stats">
  <div class="email-stat tab-stat" onclick="showTab('pending')" id="tab-pending">
    <div class="num" style="color:var(--warning)"><?= $queueStats['pending'] ?></div>
    <div class="lbl">Pending in Queue</div>
  </div>
  <div class="email-stat tab-stat" onclick="showTab('sent')" id="tab-sent">
    <div class="num" style="color:var(--success)"><?= $queueStats['sent'] ?></div>
    <div class="lbl">Emails Sent</div>
  </div>
  <div class="email-stat tab-stat" onclick="showTab('failed')" id="tab-failed">
    <div class="num" style="color:var(--danger)"><?= $queueStats['failed'] ?></div>
    <div class="lbl">Failed</div>
  </div>
  <div class="email-stat tab-stat" onclick="showTab('templates')" id="tab-templates">
    <div class="num"><?= count($templates) ?></div>
    <div class="lbl">Templates</div>
  </div>
</div>

<!-- TAB: Templates -->
<div class="tab-panel" id="panel-templates" style="display:none">
<div class="card" style="background:white">
  <div class="card-header">
    <span class="card-title">Email Templates (<?= count($templates) ?>)</span>
    <div style="display:flex;gap:8px;align-items:center">
      <!-- Category filter -->
      <div style="display:flex;gap:4px;background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:3px">
        <?php
          $cats = ['' => 'All', 'forms' => 'Forms', 'orders' => 'Orders', 'schedule' => 'Schedule', 'shipping' => 'Shipping'];
          foreach ($cats as $catVal => $catLabel):
            $active = $categoryFilter === $catVal;
        ?>
          <a href="?<?= $catVal ? 'cat=' . $catVal . '#templates' : '#templates' ?>"
             style="padding:4px 12px;border-radius:6px;font-size:12px;font-weight:600;text-decoration:none;
                    background:<?= $active ? 'white' : 'transparent' ?>;
                    color:<?= $active ? 'var(--teal)' : 'var(--muted)' ?>;
                    box-shadow:<?= $active ? '0 1px 3px rgba(0,0,0,0.1)' : 'none' ?>">
            <?= $catLabel ?>
          </a>
        <?php endforeach; ?>
      </div>
      <?php if ($isAdmin): ?>
        <button type="button" onclick="document.getElementById('email-import-modal').style.display='flex'"
          class="btn btn-sm" style="background:white;border:1px solid var(--border);color:var(--slate)">Import</button>
        <a href="email_template_edit.php" class="btn btn-primary btn-sm">+ Add Template</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($templates): ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Email Title</th>
            <th>Category</th>
            <th>Subject</th>
            <th>Rules</th>
            <th style="text-align:center">Sent</th>
            <th style="text-align:center">Pending</th>
            <th style="text-align:center">Status</th>
            <?php if ($isAdmin): ?>
              <th></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($templates as $t): ?>
            <?php
            $conds = $db->prepare("SELECT * FROM email_conditions WHERE template_id=? ORDER BY id");
            $conds->execute([$t['id']]);
            $conditions = $conds->fetchAll();

            // Build rule data for the popup. We pre-render each rule's
            // human-readable label here so the popup JS just inserts strings —
            // no logic duplication, no extra fetch.
            $ruleData = [];
            foreach ($conditions as $idx => $c) {
              $dir = $c['direction'] ?? 'after';
              $n   = (int)$c['days_after'];
              if ($dir === 'immediate') {
                $timingLabel = 'Immediately';
                $showTime    = false;
              } elseif ($dir === 'today') {
                $timingLabel = 'On the Day';
                $showTime    = true;
              } elseif ($dir === 'before') {
                $timingLabel = $n . ' day' . ($n != 1 ? 's' : '') . ' before';
                $showTime    = true;
              } else {
                $timingLabel = $n == 0 ? 'Same day' : $n . ' day' . ($n != 1 ? 's' : '') . ' after';
                $showTime    = true;
              }
              $trigger = $timingLabel . ($showTime ? ' @ ' . date('g:i A', strtotime($c['send_time'])) : '');

              $ruleData[] = [
                'index'     => $idx + 1,
                'created'   => !empty($c['created_at']) ? date('d F, Y g:i A', strtotime($c['created_at'])) : '',
                'trigger'   => $trigger,
                'status'    => $c['attendance_status'] ? ucfirst(str_replace('-', ' ', $c['attendance_status'])) : '',
                'course'    => $c['course_type'] ?: '',
                'frequency' => !empty($c['send_once_per_lead']) ? 'Once per lead' : 'Per booking',
                'is_active' => (int)($c['is_active'] ?? 1),
              ];
            }
            $ruleDataJson = htmlspecialchars(json_encode([
              'title'    => $t['title'],
              'category' => $t['category'] ?? 'orders',
              'rules'    => $ruleData,
              'editUrl'  => $isAdmin ? 'email_template_edit.php?id=' . $t['id'] : null,
            ]), ENT_QUOTES, 'UTF-8');
            ?>
            <?php
              $catColors = ['forms' => ['#e0f2fe','#0369a1'], 'orders' => ['#d1fae5','#065f46'], 'schedule' => ['#f3e8ff','#7c3aed'], 'shipping' => ['#fff7ed','#9a3412']];
              $catLabels = ['forms' => 'Forms', 'orders' => 'Orders', 'schedule' => 'Schedule', 'shipping' => 'Shipping'];
              $tCat = $t['category'] ?? 'orders';
              [$catBg, $catFg] = $catColors[$tCat] ?? ['#f1f5f9','#64748b'];
            ?>
            <tr>
              <td>
                <strong><?= clean($t['title']) ?></strong><br>
                <small style="color:var(--muted)">From: <?= clean($t['from_name'] ?: '—') ?>
                  &lt;<?= clean($t['from_email'] ?: '—') ?>&gt;</small>
              </td>
              <td>
                <span style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:4px;background:<?= $catBg ?>;color:<?= $catFg ?>">
                  <?= $catLabels[$tCat] ?? ucfirst($tCat) ?>
                </span>
              </td>
              <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                <?= clean($t['subject']) ?></td>
              <td>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <?php if ($conditions): ?>
                  <button type="button" class="btn-view-rules" data-rules="<?= $ruleDataJson ?>"
                    style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border:1px solid var(--border);border-radius:6px;background:white;color:var(--slate);cursor:pointer;font-size:12px;font-weight:500">
                    <span style="background:#e1f5ee;color:#0f6e56;font-size:10px;padding:1px 6px;border-radius:3px;font-weight:600"><?= count($conditions) ?></span>
                    View rules
                  </button>
                <?php else: ?>
                  <span style="color:var(--muted);font-size:12px">No rules</span>
                <?php endif; ?>
                <?php
                  $tCcList  = array_values(array_filter(array_map('trim', explode(',', $t['cc_emails'] ?? ''))));
                  $tBccList = array_values(array_filter(array_map('trim', explode(',', $t['bcc_emails'] ?? ''))));
                  if ($tCcList || $tBccList):
                    $tRecipJson = htmlspecialchars(json_encode(['cc' => $tCcList, 'bcc' => $tBccList]), ENT_QUOTES, 'UTF-8');
                ?>
                  <button type="button" class="btn-view-recipients" data-recipients="<?= $tRecipJson ?>"
                    style="display:inline-flex;align-items:center;padding:5px 10px;border:1px solid #bfdbfe;border-radius:6px;background:#eff6ff;color:#1d4ed8;cursor:pointer;font-size:11px;font-weight:600">
                    CC/BCC
                  </button>
                <?php endif; ?>
                </div>
              </td>
              <td style="text-align:center">
                <?php if ($t['sent_count'] > 0): ?>
                  <span style="color:var(--success);font-weight:600"><?= $t['sent_count'] ?></span>
                <?php else: ?><span style="color:var(--muted)">0</span><?php endif; ?>
              </td>
              <td style="text-align:center">
                <?php if ($t['pending_count'] > 0): ?>
                  <span style="color:var(--warning);font-weight:600"><?= $t['pending_count'] ?></span>
                <?php else: ?><span style="color:var(--muted)">0</span><?php endif; ?>
              </td>
              <td style="text-align:center">
                <?php if ($isAdmin): ?>
                  <a href="?toggle=<?= $t['id'] ?>" class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"
                    style="cursor:pointer;text-decoration:none"
                    title="Click to <?= $t['is_active'] ? 'deactivate' : 'activate' ?>">
                    <?= $t['is_active'] ? 'Active' : 'Inactive' ?>
                  </a>
                <?php else: ?>
                  <span
                    class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $t['is_active'] ? 'Active' : 'Inactive' ?></span>
                <?php endif; ?>
              </td>
              <?php if ($isAdmin): ?>
                <td>
                  <div style="display:flex;gap:6px">
                    <a href="?export=<?= $t['id'] ?>" class="btn btn-sm" style="background:white;border:1px solid var(--border);color:var(--slate)" title="Download this template as JSON">Export</a>
                    <a href="email_template_edit.php?id=<?= $t['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                    <a href="?delete=<?= $t['id'] ?>" class="btn btn-danger btn-sm"
                      onclick="return confirm('Delete this template and all its queue entries?')">Delete</a>
                  </div>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- Rules popup ──────────────────────────────────────────────────────────
         Reused across all templates. The "View rules" button on each row
         carries its rule data in a data attribute; clicking it populates and
         opens this dialog. Single popup, single set of DOM listeners, no
         duplication per row. -->
    <div id="rules-popup-backdrop" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:1000;align-items:flex-start;justify-content:center;padding:60px 20px;overflow-y:auto">
      <div id="rules-popup" style="background:white;border-radius:12px;width:560px;max-width:100%;box-shadow:0 20px 50px rgba(0,0,0,0.2);overflow:hidden">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--border)">
          <div>
            <div id="rules-popup-title" style="font-weight:600;font-size:15px;color:var(--navy)">Automation rules</div>
            <div id="rules-popup-subtitle" style="font-size:12px;color:var(--muted);margin-top:2px"></div>
          </div>
          <button type="button" onclick="closeRulesPopup()" aria-label="Close"
            style="background:transparent;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 6px;line-height:1">×</button>
        </div>
        <div id="rules-popup-body" style="padding:16px 20px;display:flex;flex-direction:column;gap:12px;max-height:60vh;overflow-y:auto"></div>
        <div style="padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:8px">
          <button type="button" onclick="closeRulesPopup()"
            style="background:transparent;border:1px solid var(--border);border-radius:6px;padding:6px 14px;font-size:12px;cursor:pointer;color:var(--slate)">Close</button>
          <a id="rules-popup-edit" href="#" style="display:none;background:var(--teal);color:white;text-decoration:none;border-radius:6px;padding:6px 14px;font-size:12px;font-weight:600">Edit template</a>
        </div>
      </div>
    </div>

    <script>
    (function () {
      var backdrop = document.getElementById('rules-popup-backdrop');
      var titleEl  = document.getElementById('rules-popup-title');
      var subEl    = document.getElementById('rules-popup-subtitle');
      var bodyEl   = document.getElementById('rules-popup-body');
      var editEl   = document.getElementById('rules-popup-edit');

      function escapeHtml(s) {
        if (s == null) return '';
        return String(s).replace(/[&<>"']/g, function (m) {
          return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[m];
        });
      }

      function row(label, valueHtml) {
        return '<div style="display:grid;grid-template-columns:110px 1fr;gap:8px;font-size:12px;align-items:start">' +
                 '<div style="color:var(--muted)">' + escapeHtml(label) + '</div>' +
                 '<div>' + valueHtml + '</div>' +
               '</div>';
      }

      function pill(text, bg, fg) {
        return '<span style="background:' + bg + ';color:' + fg +
               ';font-size:11px;padding:2px 8px;border-radius:4px;font-weight:600">' +
               escapeHtml(text) + '</span>';
      }

      function renderRule(r, cat) {
        var isActive = r.is_active !== 0;
        var isLeadCat = (cat === 'forms' || cat === 'orders');
        var dotColor = isActive ? 'var(--teal)' : '#94a3b8';
        var meta = r.created
          ? '<span style="font-size:11px;color:var(--muted)">Created ' + escapeHtml(r.created) + '</span>'
          : '<span style="font-size:11px;color:#f59e0b">Not yet saved</span>';
        var statusHtml = r.status
          ? pill(r.status, '#eaf3de', '#173404')
          : '<span style="color:var(--muted);font-size:12px">Any status</span>';
        var courseHtml = r.course
          ? pill(r.course, '#eeedfe', '#26215c')
          : '<span style="color:var(--muted);font-size:12px">Any type</span>';
        var activeHtml = isActive
          ? pill('Active', '#d1fae5', '#065f46')
          : pill('Paused', '#fee2e2', '#991b1b');

        return '<div style="border:1px solid var(--border);border-radius:8px;padding:14px">' +
                 '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">' +
                   '<div style="display:flex;align-items:center;gap:6px">' +
                     '<span style="width:8px;height:8px;border-radius:50%;background:' + dotColor + '"></span>' +
                     '<span style="font-size:12px;color:var(--muted);font-weight:600">Rule ' + r.index + '</span>' +
                   '</div>' + meta +
                 '</div>' +
                 '<div style="display:flex;flex-direction:column;gap:8px">' +
                   row('Trigger',     pill(r.trigger, '#e6f1fb', '#0c447c')) +
                   row('When status', statusHtml) +
                   (isLeadCat ? '' : row('Course type', courseHtml)) +
                   row('Frequency',   '<span style="font-size:12px">' + escapeHtml(r.frequency) + '</span>') +
                   row('Rule status', activeHtml) +
                 '</div>' +
               '</div>';
      }

      function openRulesPopup(data) {
        titleEl.textContent = 'Automation rules';
        var n = (data.rules || []).length;
        subEl.textContent  = data.title + ' · ' + n + ' rule' + (n === 1 ? '' : 's');
        var cat = data.category || 'orders';
        bodyEl.innerHTML = (data.rules || []).map(function(r) { return renderRule(r, cat); }).join('') ||
          '<div style="text-align:center;padding:24px;color:var(--muted);font-size:13px">No rules.</div>';
        if (data.editUrl) { editEl.href = data.editUrl; editEl.style.display = 'inline-block'; }
        else              { editEl.style.display = 'none'; }
        backdrop.style.display = 'flex';
        document.body.style.overflow = 'hidden';
      }

      window.closeRulesPopup = function () {
        backdrop.style.display = 'none';
        document.body.style.overflow = '';
      };

      // Click-to-open
      document.querySelectorAll('.btn-view-rules').forEach(function (btn) {
        btn.addEventListener('click', function () {
          try {
            openRulesPopup(JSON.parse(btn.getAttribute('data-rules')));
          } catch (e) { console.error('Bad rule data', e); }
        });
      });

      // Click backdrop to close, but ignore clicks inside the popup itself
      backdrop.addEventListener('click', function (e) {
        if (e.target === backdrop) closeRulesPopup();
      });

      // Esc to close
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && backdrop.style.display === 'flex') closeRulesPopup();
      });
    })();
    </script>
  <?php else: ?>
    <div class="empty-state">
      <div class="icon">✉</div>
      <h3>No email templates yet</h3>
      <?php if ($isAdmin): ?>
        <p style="color:var(--muted);margin-bottom:16px">Create your first automated email template to get started.</p>
        <a href="email_template_edit.php" class="btn btn-primary">+ Add Template</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-templates -->

<!-- Email Preview Modal -->
<div id="preview-modal" style="display:none;position:fixed;inset:0;z-index:1000;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(860px,95vw);height:85vh;display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="display:flex;align-items:center;gap:12px;padding:14px 20px;border-bottom:1px solid var(--border);flex-shrink:0">
      <div style="flex:1;min-width:0">
        <div id="pm-subject" style="font-weight:700;font-size:14px;color:var(--navy);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"></div>
        <div id="pm-to" style="font-size:12px;color:var(--muted);margin-top:2px"></div>
      </div>
      <button onclick="closePreview()" style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px;border-radius:4px" title="Close">&#x2715;</button>
    </div>
    <div style="flex:1;overflow:hidden;background:#f1f5f9;padding:16px">
      <iframe id="pm-frame" style="width:100%;height:100%;border:none;background:white;border-radius:8px" sandbox="allow-same-origin"></iframe>
    </div>
  </div>
</div>

<!-- TAB: Pending Queue -->
<div class="tab-panel" id="panel-pending">
<div class="card">
  <div class="card-header">
    <span class="card-title">Pending Queue (<?= count($pendingHistory) ?>)</span>
    <span style="font-size:12px;color:var(--muted)">Emails waiting to be sent on next processor run</span>
  </div>
  <?php if ($pendingHistory): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Rule</th>
          <th>Subject</th>
          <th>Course Date</th>
          <th>Scheduled At</th>
          <th>Trigger</th>
          <th style="width:120px">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pendingHistory as $q): ?>
          <tr>
            <td>
              <strong><?= clean($q['recipient_name']) ?></strong><br>
              <small style="color:var(--muted)"><?= clean($q['recipient_email']) ?></small>
            </td>
            <td style="font-size:12px"><?= clean($q['template_title']) ?></td>
            <td style="font-size:11px;color:var(--slate);max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= htmlspecialchars($q['rule_name']) ?>">
              <?= $q['rule_name'] ? clean($q['rule_name']) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= clean($q['subject']) ?></td>
            <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
              <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00' ? date('d F, Y', strtotime($q['course_date'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;white-space:nowrap">
              <?= !empty($q['scheduled_at']) ? date('d M Y H:i', strtotime($q['scheduled_at'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td>
              <?php $src = $q['trigger_source'] ?? 'cron'; ?>
              <span class="badge" style="font-size:10px;background:<?= $src==='status_change'?'#fdf4ff':'#eff6ff' ?>;color:<?= $src==='status_change'?'#7e22ce':'#1d4ed8' ?>;border:1px solid <?= $src==='status_change'?'#e9d5ff':'#bfdbfe' ?>">
                <?= $src === 'status_change' ? 'Status Change' : 'Scheduled' ?>
              </span>
            </td>
            <td>
              <div style="display:flex;gap:4px;flex-wrap:wrap">
                <button type="button" class="btn btn-secondary btn-sm"
                  style="font-size:10px;padding:2px 8px"
                  onclick="showPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['subject'])) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['recipient_email'] . '>')) ?>)">&#128065; Preview</button>
                <?php
                  $pqCcList  = array_values(array_filter(array_map('trim', explode(',', $q['cc_emails'] ?? ''))));
                  $pqBccList = array_values(array_filter(array_map('trim', explode(',', $q['bcc_emails'] ?? ''))));
                  if ($pqCcList || $pqBccList):
                    $pqRecipJson = htmlspecialchars(json_encode(['cc' => $pqCcList, 'bcc' => $pqBccList]), ENT_QUOTES, 'UTF-8');
                ?>
                <button type="button" class="btn-view-recipients" data-recipients="<?= $pqRecipJson ?>"
                  style="font-size:10px;padding:2px 8px;border:1px solid #bfdbfe;border-radius:4px;background:#eff6ff;color:#1d4ed8;cursor:pointer;font-weight:600">CC/BCC</button>
                <?php endif; ?>
                <?php if ($isAdmin): ?>
                <button type="button" class="btn btn-danger btn-sm cancel-queue-btn"
                  data-queue-id="<?= (int)$q['id'] ?>"
                  style="font-size:10px;padding:2px 8px"
                  onclick="cancelQueueItem(this, <?= (int)$q['id'] ?>)">Cancel</button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:10px">✅</div>
      <strong>No emails pending.</strong><br>
      <span style="font-size:13px">Queue is empty — everything has been sent or nothing matched yet.</span>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-pending -->

<!-- TAB: Sent History -->
<div class="tab-panel" id="panel-sent" style="display:none">
<div class="card">
  <div class="card-header">
    <span class="card-title">Sent History (<?= count($sentHistory) ?>)</span>
    <div style="display:flex;align-items:center;gap:12px">
      <span style="font-size:12px;color:var(--muted)">Last 50 emails sent</span>
      <?php if ($isAdmin && $queueStats['sent'] > 0): ?>
        <form method="POST" style="margin:0">
          <button name="clear_sent" value="1" class="btn btn-danger btn-sm"
            onclick="return confirm('Clear all sent history? This cannot be undone.')">Clear History</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($sentHistory): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Rule</th>
          <th>Subject</th>
          <th>Course Date</th>
          <th>Sent At</th>
          <th>Trigger</th>
          <th style="width:90px">Preview</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($sentHistory as $q): ?>
          <?php
            $sentAt = '';
            if (!empty($q['sent_at'])) {
              $sentAt = date('d F, Y g:i A', strtotime($q['sent_at']));
            }
          ?>
          <tr>
            <td>
              <strong><?= clean($q['recipient_name']) ?></strong><br>
              <small style="color:var(--muted)"><?= clean($q['recipient_email']) ?></small>
            </td>
            <td style="font-size:12px"><?= clean($q['template_title']) ?></td>
            <td style="font-size:11px;color:var(--slate);max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= htmlspecialchars($q['rule_name']) ?>">
              <?= $q['rule_name'] ? clean($q['rule_name']) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= clean($q['subject']) ?></td>
            <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
              <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00' ? date('d F, Y', strtotime($q['course_date'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;white-space:nowrap;color:var(--success);font-weight:600"><?= $sentAt ?></td>
            <td>
              <?php $src = $q['trigger_source'] ?? 'cron'; ?>
              <span class="badge" style="font-size:10px;background:<?= $src==='status_change'?'#fdf4ff':'#eff6ff' ?>;color:<?= $src==='status_change'?'#7e22ce':'#1d4ed8' ?>;border:1px solid <?= $src==='status_change'?'#e9d5ff':'#bfdbfe' ?>">
                <?= $src === 'status_change' ? 'Status Change' : 'Scheduled' ?>
              </span>
            </td>
            <td>
              <div style="display:flex;gap:4px;flex-wrap:wrap">
                <button type="button" class="btn btn-secondary btn-sm"
                  style="font-size:10px;padding:2px 8px"
                  onclick="showPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['subject'])) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['recipient_email'] . '>')) ?>)">&#128065; Preview</button>
                <?php
                  $shCcList  = array_values(array_filter(array_map('trim', explode(',', $q['cc_emails'] ?? ''))));
                  $shBccList = array_values(array_filter(array_map('trim', explode(',', $q['bcc_emails'] ?? ''))));
                  if ($shCcList || $shBccList):
                    $shRecipJson = htmlspecialchars(json_encode(['cc' => $shCcList, 'bcc' => $shBccList]), ENT_QUOTES, 'UTF-8');
                ?>
                <button type="button" class="btn-view-recipients" data-recipients="<?= $shRecipJson ?>"
                  style="font-size:10px;padding:2px 8px;border:1px solid #bfdbfe;border-radius:4px;background:#eff6ff;color:#1d4ed8;cursor:pointer;font-weight:600">CC/BCC</button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:10px">📭</div>
      <strong>No emails sent yet.</strong>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-sent -->

<!-- TAB: Failed -->
<div class="tab-panel" id="panel-failed" style="display:none">
<div class="card">
  <div class="card-header">
    <span class="card-title">Failed Emails</span>
    <?php if ($isAdmin && $queueStats['failed'] > 0): ?>
      <form method="POST" style="margin:0">
        <button name="clear_failed" value="1" class="btn btn-danger btn-sm"
          onclick="return confirm('Clear all failed queue entries?')">Clear All Failed</button>
      </form>
    <?php endif; ?>
  </div>
  <?php
    $failedHistory = [];
    try {
      $failedHistory = $db->query("
        SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
               q.scheduled_at, q.error_message,
               COALESCE(q.trigger_source,'cron') AS trigger_source,
               COALESCE(q.rule_name, '') AS rule_name,
               COALESCE(q.template_title_snapshot, t.title, '(deleted)') AS template_title,
               COALESCE(q.course_date, a.appointment_date) AS course_date
        FROM   email_queue q
        LEFT   JOIN email_templates t ON t.id = q.template_id
        LEFT   JOIN appointments a    ON a.id = q.appointment_id
        WHERE  q.status = 'failed'
        ORDER  BY q.scheduled_at DESC
        LIMIT  50
      ")->fetchAll();
    } catch (Throwable $e) {
      try {
        $failedHistory = $db->query("
          SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
                 q.scheduled_at, q.error_message, 'cron' AS trigger_source,
                 '' AS rule_name,
                 COALESCE(t.title, '(deleted)') AS template_title,
                 NULL AS course_date
          FROM   email_queue q
          LEFT   JOIN email_templates t ON t.id = q.template_id
          WHERE  q.status = 'failed'
          ORDER  BY q.scheduled_at DESC
          LIMIT  50
        ")->fetchAll();
      } catch (Throwable $e2) {}
    }
  ?>
  <?php if ($failedHistory): ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Recipient</th>
          <th>Template</th>
          <th>Subject</th>
          <th>Course Date</th>
          <th>Error</th>
          <th style="width:90px">Preview</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($failedHistory as $q): ?>
          <tr>
            <td>
              <strong><?= clean($q['recipient_name']) ?></strong><br>
              <small style="color:var(--muted)"><?= clean($q['recipient_email']) ?></small>
            </td>
            <td style="font-size:12px"><?= clean($q['template_title']) ?></td>
            <td style="font-size:12px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= clean($q['subject']) ?></td>
            <td style="font-size:12px;white-space:nowrap;font-weight:600;color:var(--navy)">
              <?= !empty($q['course_date']) && $q['course_date'] !== '0000-00-00' ? date('d F, Y', strtotime($q['course_date'])) : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td style="font-size:12px;color:var(--danger)"><?= clean($q['error_message'] ?: 'Unknown error') ?></td>
            <td>
              <button type="button" class="btn btn-secondary btn-sm"
                style="font-size:10px;padding:2px 8px"
                onclick="showPreview(<?= (int)$q['id'] ?>, <?= htmlspecialchars(json_encode($q['subject'])) ?>, <?= htmlspecialchars(json_encode(($q['recipient_name'] ? $q['recipient_name'] . ' ' : '') . '<' . $q['recipient_email'] . '>')) ?>)">&#128065; Preview</button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:10px">🎉</div>
      <strong>No failed emails.</strong>
    </div>
  <?php endif; ?>
</div>
</div><!-- end panel-failed -->

<script>
function showTab(name) {
  // Hide all panels
  document.querySelectorAll('.tab-panel').forEach(function(p) { p.style.display = 'none'; });
  // Remove active from all tabs
  document.querySelectorAll('.tab-stat').forEach(function(t) { t.classList.remove('active'); });
  // Show selected panel
  var panel = document.getElementById('panel-' + name);
  if (panel) panel.style.display = 'block';
  // Activate selected tab
  var tab = document.getElementById('tab-' + name);
  if (tab) tab.classList.add('active');
  // Remember in URL hash
  location.hash = name;
}

// On load, check hash or default to pending
(function() {
  var hash = location.hash.replace('#','');
  var valid = ['pending','sent','failed','templates'];
  showTab(valid.indexOf(hash) !== -1 ? hash : 'pending');
})();
function showPreview(queueId, subject, toLabel) {
  var modal = document.getElementById('preview-modal');
  var frame = document.getElementById('pm-frame');
  document.getElementById('pm-subject').textContent = subject;
  document.getElementById('pm-to').textContent = 'To: ' + toLabel;
  frame.srcdoc = '<div style="font-family:sans-serif;padding:40px;color:#64748b;text-align:center">Loading preview…</div>';
  modal.style.display = 'flex';
  fetch('email_templates.php?preview=' + queueId)
    .then(function(r) { return r.json(); })
    .then(function(d) {
      frame.srcdoc = d.body_html ||
        '<div style="font-family:sans-serif;padding:40px;color:#94a3b8;text-align:center">No HTML content stored for this email.</div>';
    })
    .catch(function() {
      frame.srcdoc = '<div style="font-family:sans-serif;padding:40px;color:#dc2626;text-align:center">Failed to load preview.</div>';
    });
}
function closePreview() {
  document.getElementById('preview-modal').style.display = 'none';
  document.getElementById('pm-frame').srcdoc = '';
}
document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closePreview(); });
document.getElementById('preview-modal').addEventListener('click', function(e) { if (e.target === this) closePreview(); });

// Cancel individual pending queue item
function cancelQueueItem(btn, queueId) {
  if (!confirm('Cancel this scheduled email? It will be permanently removed from the queue.')) return;
  btn.disabled = true;
  btn.textContent = '...';
  fetch('email_templates.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: 'cancel_queue_item=1&ajax=1&queue_id=' + queueId
  })
  .then(function(r) { return r.json(); })
  .then(function(d) {
    if (d.success && d.cancelled > 0) {
      var row = btn.closest('tr');
      if (row) row.style.display = 'none';
      // Update pending count in tab
      var countEl = document.querySelector('#tab-pending .num');
      if (countEl) countEl.textContent = Math.max(0, parseInt(countEl.textContent) - 1);
    } else {
      btn.textContent = 'Cancel';
      btn.disabled = false;
      alert('Could not cancel — email may have already been sent.');
    }
  })
  .catch(function() {
    btn.textContent = 'Cancel';
    btn.disabled = false;
  });
}
</script>

<!-- Import Email Template Modal -->
<div id="email-import-modal" style="display:none;position:fixed;inset:0;z-index:1200;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
  <div style="background:white;border-radius:12px;width:min(460px,95vw);box-shadow:0 24px 60px rgba(0,0,0,.25);overflow:hidden">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--border)">
      <div style="font-weight:600;font-size:15px;color:var(--navy)">Import Email Template</div>
      <button onclick="document.getElementById('email-import-modal').style.display='none'"
        style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--muted);line-height:1;padding:4px 8px">&#x2715;</button>
    </div>
    <form method="POST" enctype="multipart/form-data" style="padding:20px;display:flex;flex-direction:column;gap:16px">
      <p style="font-size:13px;color:var(--slate);margin:0">Upload a previously exported email template <code>.json</code> file. A new template will be created — your existing templates are not affected.</p>
      <div>
        <label style="display:block;font-size:13px;font-weight:500;margin-bottom:6px;color:var(--navy)">Template file (.json)</label>
        <input type="file" name="import_file" accept=".json,application/json" required
          style="width:100%;font-size:13px;padding:8px;border:1px solid var(--border);border-radius:6px;background:white;box-sizing:border-box">
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" onclick="document.getElementById('email-import-modal').style.display='none'"
          style="background:white;border:1px solid var(--border);border-radius:6px;padding:8px 16px;font-size:13px;cursor:pointer;color:var(--slate)">Cancel</button>
        <button type="submit" name="import_template" value="1" class="btn btn-primary" style="font-size:13px">Import</button>
      </div>
    </form>
  </div>
</div>
<script>
document.getElementById('email-import-modal').addEventListener('click', function(e) { if (e.target === this) this.style.display = 'none'; });
document.addEventListener('keydown', function(e) { if (e.key === 'Escape') document.getElementById('email-import-modal').style.display = 'none'; });
</script>

<!-- CC/BCC Recipients Popup ─────────────────────────────────────────────────
     Shared across all tabs. Each "CC/BCC" button carries recipient JSON in
     data-recipients; clicking it populates and opens this dialog. -->
<div id="recipients-popup-backdrop" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:1050;align-items:flex-start;justify-content:center;padding:60px 20px;overflow-y:auto">
  <div style="background:white;border-radius:12px;width:480px;max-width:100%;box-shadow:0 20px 50px rgba(0,0,0,0.2);overflow:hidden">
    <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--border)">
      <div style="font-weight:600;font-size:15px;color:var(--navy)">CC / BCC Recipients</div>
      <button type="button" onclick="closeRecipientsPopup()" aria-label="Close"
        style="background:transparent;border:none;font-size:22px;color:var(--muted);cursor:pointer;padding:0 6px;line-height:1">×</button>
    </div>
    <div id="recipients-popup-body" style="padding:20px;display:flex;flex-direction:column;gap:16px;max-height:60vh;overflow-y:auto"></div>
    <div style="padding:12px 20px;border-top:1px solid var(--border);display:flex;justify-content:flex-end">
      <button type="button" onclick="closeRecipientsPopup()"
        style="background:transparent;border:1px solid var(--border);border-radius:6px;padding:6px 14px;font-size:12px;cursor:pointer;color:var(--slate)">Close</button>
    </div>
  </div>
</div>
<script>
(function () {
  var rpBackdrop = document.getElementById('recipients-popup-backdrop');
  var rpBody     = document.getElementById('recipients-popup-body');

  function rpEsc(s) {
    if (s == null) return '';
    return String(s).replace(/[&<>"']/g, function(m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  function rpPill(email, bg, fg, border) {
    return '<span style="display:inline-flex;align-items:center;background:' + bg + ';color:' + fg +
           ';border:1px solid ' + border + ';font-size:12px;padding:4px 10px;border-radius:20px;font-weight:500">' +
           rpEsc(email) + '</span>';
  }

  function openRecipientsPopup(data) {
    var cc  = Array.isArray(data.cc)  ? data.cc.filter(Boolean)  : [];
    var bcc = Array.isArray(data.bcc) ? data.bcc.filter(Boolean) : [];
    var html = '';
    if (cc.length) {
      html += '<div><div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:8px">CC (' + cc.length + ')</div>' +
              '<div style="display:flex;flex-wrap:wrap;gap:6px">' + cc.map(function(e) { return rpPill(e,'#eff6ff','#1d4ed8','#bfdbfe'); }).join('') + '</div></div>';
    }
    if (bcc.length) {
      html += '<div><div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:8px">BCC (' + bcc.length + ')</div>' +
              '<div style="display:flex;flex-wrap:wrap;gap:6px">' + bcc.map(function(e) { return rpPill(e,'#fdf4ff','#7c3aed','#e9d5ff'); }).join('') + '</div></div>';
    }
    if (!html) {
      html = '<div style="text-align:center;padding:24px;color:var(--muted);font-size:13px">No CC or BCC recipients.</div>';
    }
    rpBody.innerHTML = html;
    rpBackdrop.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }

  window.closeRecipientsPopup = function () {
    rpBackdrop.style.display = 'none';
    document.body.style.overflow = '';
  };

  document.querySelectorAll('.btn-view-recipients').forEach(function (btn) {
    btn.addEventListener('click', function () {
      try { openRecipientsPopup(JSON.parse(btn.getAttribute('data-recipients'))); }
      catch(e) { console.error('Bad recipients data', e); }
    });
  });

  rpBackdrop.addEventListener('click', function(e) {
    if (e.target === rpBackdrop) closeRecipientsPopup();
  });

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && rpBackdrop.style.display === 'flex') closeRecipientsPopup();
  });
})();
</script>

<?php renderFooter(); ?>
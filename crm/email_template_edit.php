<?php
require_once 'config.php';
require_once 'includes/layout.php';
$emailCfg = require __DIR__ . '/config/email.php';
requireLogin();

$db = getDB();
$currentUser = currentUser();
$isAdmin = ($currentUser['role'] ?? '') === 'admin';

if (!$isAdmin) {
  header('Location: email_templates.php');
  exit;
}

$templateId = (int) ($_GET['id'] ?? 0);
$template = null;
$conditions = [];
$globalStatus = '';

// Load dynamic product-attribute variable tags for the Insert Variable dropdown
$attrVars = [];
try {
  $attrVars = $db->query(
    "SELECT attr_key, attr_label, var_tag FROM woo_attribute_registry ORDER BY attr_label ASC"
  )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
  $attrVars = [];
}

if ($templateId) {
  $stmt = $db->prepare("SELECT * FROM email_templates WHERE id=?");
  $stmt->execute([$templateId]);
  $template = $stmt->fetch();
  if (!$template) {
    setFlash('error', 'Template not found.');
    header('Location: email_templates.php');
    exit;
  }
  $cs = $db->prepare("SELECT * FROM email_conditions WHERE template_id=? ORDER BY id");
  $cs->execute([$templateId]);
  $conditions = $cs->fetchAll();
  $globalStatus = $conditions[0]['attendance_status'] ?? '';
}
$category = $template['category'] ?? 'orders';

if (isset($_GET['remove_attachment']) && $templateId) {
  $idx = (int) $_GET['remove_attachment'];
  $stmt = $db->prepare("SELECT attachments FROM email_templates WHERE id=?");
  $stmt->execute([$templateId]);
  $row = $stmt->fetch();
  $list = json_decode($row['attachments'] ?? '[]', true) ?: [];
  if (isset($list[$idx])) {
    $path = __DIR__ . '/uploads/email_attachments/' . $list[$idx];
    if (file_exists($path))
      @unlink($path);
    array_splice($list, $idx, 1);
    $db->prepare("UPDATE email_templates SET attachments=? WHERE id=?")->execute([json_encode(array_values($list)), $templateId]);
  }
  header('Location: email_template_edit.php?id=' . $templateId);
  exit;
}

function replaceTemplateVars(string $tmpl, array $row, array $extraVars = []): string
{
  $courseType = trim($row['course_type'] ?? $row['appt_course_type'] ?? '');
  $courseName = trim($row['woo_product_name'] ?? '') ?: trim($row['course_name'] ?? '');
  $fullName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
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
  $courseAddress = nl2br(htmlspecialchars(trim($row['training_address'] ?? '')));
  $vars = [
    '{{Name}}' => $fullName,
    '{{Email}}' => trim($row['email'] ?? ''),
    '{{Phone}}' => trim($row['phone'] ?? ''),
    '{{CourseName}}' => $courseName,
    '{{CourseType}}' => $courseType,
    '{{CourseDate}}' => $courseDate,
    '{{CourseTime}}' => $courseTime,
    '{{CourseLocation}}' => $courseLocation,
    '{{CourseAddress}}' => $courseAddress,
    '{{AttendanceStatus}}' => ucfirst(str_replace('-', ' ', trim($row['status'] ?? ''))),
    '{{AmountPaid}}' => '£' . number_format((float) ($row['amount_paid'] ?? 0), 2),
    '{{PaymentMethod}}' => trim($row['payment_method'] ?? ''),
    '{{Qualification}}' => trim($row['qualification'] ?? ''),
    '{{PreferredFirstName}}' => $preferredFirstName,
    // Backward-compat aliases
    '{{PreferredName}}' => $preferredFirstName,
    '{{Location}}' => $courseLocation,
    '{{TrainingAddress}}' => $courseAddress,
  ];
  // Merge dynamic product-attribute variables (e.g. {{Attr_TrainingVenue}})
  if (!empty($extraVars)) {
    $vars = array_merge($vars, $extraVars);
  }
  return str_replace(array_keys($vars), array_values($vars), $tmpl);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_now' && $templateId) {
  $stmt = $db->prepare("SELECT * FROM email_templates WHERE id=?");
  $stmt->execute([$templateId]);
  $tmpl = $stmt->fetch();
  if (!$tmpl) {
    setFlash('error', 'Template not found.');
    header('Location: email_template_edit.php?id=' . $templateId);
    exit;
  }
  $sendToEmail = trim($_POST['send_now_to'] ?? $tmpl['to_email'] ?? '');
  if (!$sendToEmail || !filter_var($sendToEmail, FILTER_VALIDATE_EMAIL)) {
    setFlash('error', 'Send Now requires a valid "To Email" address.');
    header('Location: email_template_edit.php?id=' . $templateId);
    exit;
  }
  $fromName = $tmpl['from_name'] ?: ($emailCfg['sender_name'] ?? 'Excel Hearing');
  $fromEmail = $tmpl['from_email'] ?: ($emailCfg['sender_email'] ?? 'info@excelhearing.co.uk');
  $replyTo = $tmpl['reply_to_email'] ?: $fromEmail;
  $subject = $tmpl['subject'];
  $bodyHtml = $tmpl['body_html'];
  $leadRow = null;
  try {
    $ls = $db->prepare("SELECT l.*,a.id AS appt_id,a.appointment_date,a.appointment_time,a.course_type AS appt_course_type,a.status,a.training_location,a.training_address,a.amount_paid,a.payment_method,a.woo_product_name,c.name AS course_name FROM leads l LEFT JOIN appointments a ON a.lead_id=l.id AND a.status!='cancelled' LEFT JOIN courses c ON c.id=a.course_id WHERE l.email=? ORDER BY a.appointment_date DESC LIMIT 1");
    $ls->execute([$sendToEmail]);
    $leadRow = $ls->fetch();
  } catch (Throwable $e) {
    $leadRow = null;
  }
  if ($leadRow) {
    $leadRow['course_type'] = $leadRow['appt_course_type'] ?? '';
    // Load WooCommerce attribute variables for the matched appointment ({{Attr_XxxYyy}} tags)
    $extraVars = [];
    if (!empty($leadRow['appt_id'])) {
      try {
        $attrStmt = $db->prepare(
          "SELECT attr_key, attr_value FROM appointment_attributes WHERE appointment_id = ?"
        );
        $attrStmt->execute([$leadRow['appt_id']]);
        foreach ($attrStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
          $k = preg_replace('/^pa_/', '', $ar['attr_key']);
          $k = str_replace(['-', '_', ' '], ' ', $k);
          $tag = '{{Attr_' . str_replace(' ', '', ucwords(strtolower($k))) . '}}';
          $extraVars[$tag] = $ar['attr_value'];
        }
      } catch (Throwable $e) {
      }
    }
    $subject = replaceTemplateVars($subject, $leadRow, $extraVars);
    $bodyHtml = replaceTemplateVars($bodyHtml, $leadRow, $extraVars);
    $tagNote = ' (tags replaced)';
  } else {
    $tagNote = ' (no match)';
  }
  $attachments = json_decode($tmpl['attachments'] ?? '[]', true) ?: [];
  $invoicePdfNote = '';
  if (!empty($tmpl['attach_invoice_pdf']) && $leadRow && !empty($leadRow['id'])) {
      require_once __DIR__ . '/includes/invoice_pdf.php';
      $pdf = generateInvoicePdf($db, (int) $leadRow['id'], !empty($leadRow['appt_id']) ? (int) $leadRow['appt_id'] : null);
      if ($pdf['ok']) {
          $attachments[] = $pdf['filename'];
          $invoicePdfNote = ' [Invoice PDF attached]';
      } else {
          $invoicePdfNote = ' [Invoice PDF skipped: ' . $pdf['error'] . ']';
          error_log('[invoice_pdf send_now] ' . $pdf['error']);
      }
  } elseif (!empty($tmpl['attach_invoice_pdf']) && !$leadRow) {
      $invoicePdfNote = ' [Invoice PDF skipped: no matching lead for ' . $sendToEmail . ']';
  }
  $success = false;
  $errMsg = '';
  try {
    if (!empty($attachments)) {
      $boundary = 'b_' . md5(uniqid('', true));
      $headers = implode("\r\n", ['MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="' . $boundary . '"', 'From: ' . $fromName . ' <' . $fromEmail . '>', 'Reply-To: ' . $replyTo, 'X-Mailer: PHP/' . PHP_VERSION]);
      $body = '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($bodyHtml)) . "\r\n";
      foreach ($attachments as $filename) {
        $fp = __DIR__ . '/uploads/email_attachments/' . basename($filename);
        if (!file_exists($fp))
          continue;
        $body .= '--' . $boundary . "\r\nContent-Type: application/octet-stream; name=\"" . basename($filename) . "\"\r\nContent-Disposition: attachment; filename=\"" . basename($filename) . "\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode(file_get_contents($fp))) . "\r\n";
      }
      $body .= '--' . $boundary . '--';
      $success = mail($sendToEmail, $subject, $body, $headers);
    } else {
      $headers = implode("\r\n", ['MIME-Version: 1.0', 'Content-Type: text/html; charset=UTF-8', 'From: ' . $fromName . ' <' . $fromEmail . '>', 'Reply-To: ' . $replyTo, 'X-Mailer: PHP/' . PHP_VERSION]);
      $success = mail($sendToEmail, $subject, $bodyHtml, $headers);
    }
  } catch (Throwable $e) {
    $errMsg = $e->getMessage();
  }
  if ($success) {
    setFlash('success', 'Email sent to ' . htmlspecialchars($sendToEmail) . $tagNote . $invoicePdfNote . '.');
  } else {
    setFlash('error', 'Send Now failed: ' . ($errMsg ?: 'mail() returned false') . $invoicePdfNote);
  }
  header('Location: email_template_edit.php?id=' . $templateId);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'send_now') {
  // Increase resources for large template + automation rule saves
  ini_set('memory_limit', '512M');
  ini_set('max_execution_time', 300);
  error_log('Email template save initiated at ' . date('Y-m-d H:i:s'));

  $title = $_POST['title'] ?? '';
  $subject = $_POST['subject'] ?? '';
  $fromName = $_POST['from_name'] ?? '';
  $fromEmail = $_POST['from_email'] ?? '';
  $replyTo = $_POST['reply_to_email'] ?? '';
  $toEmail = $_POST['to_email'] ?? '';
  $bodyHtml = $_POST['body_html'] ?? '';
  $isActive = isset($_POST['is_active']) ? 1 : 0;
  $categoryPost = in_array($_POST['category'] ?? '', ['forms', 'orders', 'schedule', 'shipping']) ? $_POST['category'] : 'orders';
  $receiverType = in_array($_POST['receiver_type'] ?? '', ['customer', 'other']) ? $_POST['receiver_type'] : 'customer';
  $receiverOtherEmails = json_encode(array_values(array_filter(array_map('trim', json_decode($_POST['receiver_other_emails'] ?? '[]', true) ?: []))));
  $ccEnabled = isset($_POST['cc_enabled']) ? 1 : 0;
  $ccEmails = json_encode(array_values(array_filter(array_map('trim', json_decode($_POST['cc_emails'] ?? '[]', true) ?: []))));
  $bccEnabled = isset($_POST['bcc_enabled']) ? 1 : 0;
  $bccEmails = json_encode(array_values(array_filter(array_map('trim', json_decode($_POST['bcc_emails'] ?? '[]', true) ?: []))));
  $attachInvoicePdf = isset($_POST['attach_invoice_pdf']) ? 1 : 0;
  $title = trim($title);
  $subject = trim($subject);
  $errors = [];
  if (!$title)
    $errors[] = 'Title is required.';
  if (!$subject)
    $errors[] = 'Subject is required.';
  if (!$errors) {
    $existingAttachments = [];
    if ($templateId) {
      $stmt = $db->prepare("SELECT attachments FROM email_templates WHERE id=?");
      $stmt->execute([$templateId]);
      $row = $stmt->fetch();
      $existingAttachments = json_decode($row['attachments'] ?? '[]', true) ?: [];
    }
    if (!empty($_FILES['attachments']['name'][0])) {
      $uploadDir = __DIR__ . '/uploads/email_attachments/';
      if (!is_dir($uploadDir))
        mkdir($uploadDir, 0755, true);
      foreach ($_FILES['attachments']['name'] as $i => $origName) {
        if ($_FILES['attachments']['error'][$i] !== UPLOAD_ERR_OK)
          continue;
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg', 'gif']))
          continue;
        $safeName = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $origName);
        move_uploaded_file($_FILES['attachments']['tmp_name'][$i], $uploadDir . $safeName);
        $existingAttachments[] = $safeName;
      }
    }
    $attachmentsJson = !empty($existingAttachments) ? json_encode($existingAttachments) : null;

    try {
      if ($templateId) {
        $db->prepare("UPDATE email_templates SET category=?,title=?,subject=?,from_name=?,from_email=?,reply_to_email=?,to_email=?,body_html=?,attachments=?,is_active=?,receiver_type=?,receiver_other_emails=?,cc_enabled=?,cc_emails=?,bcc_enabled=?,bcc_emails=?,attach_invoice_pdf=?,updated_at=NOW() WHERE id=?")->execute([$categoryPost, $title, $subject, $fromName, $fromEmail, $replyTo, $toEmail ?: null, $bodyHtml, $attachmentsJson, $isActive, $receiverType, $receiverOtherEmails, $ccEnabled, $ccEmails, $bccEnabled, $bccEmails, $attachInvoicePdf, $templateId]);
      } else {
        $db->prepare("INSERT INTO email_templates(category,title,subject,from_name,from_email,reply_to_email,to_email,body_html,attachments,is_active,receiver_type,receiver_other_emails,cc_enabled,cc_emails,bcc_enabled,bcc_emails,attach_invoice_pdf)VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([$categoryPost, $title, $subject, $fromName, $fromEmail, $replyTo, $toEmail ?: null, $bodyHtml, $attachmentsJson, $isActive, $receiverType, $receiverOtherEmails, $ccEnabled, $ccEmails, $bccEnabled, $bccEmails, $attachInvoicePdf]);
        $templateId = (int) $db->lastInsertId();
      }
    } catch (PDOException $e) {
      error_log('Template save database error: ' . $e->getMessage());
      setFlash('error', 'Database error saving template: ' . substr($e->getMessage(), 0, 100));
      header('Location: email_template_edit.php' . ($templateId ? '?id=' . $templateId : ''));
      exit;
    }
    // Single global status applies to all rules for this template
    $globalStatusPost = trim($_POST['cond_status'] ?? '');
    $courseTypesPost = $_POST['cond_course_type'] ?? [];
    $daysBefore = $_POST['cond_days'] ?? [];
    $sendTimes = $_POST['cond_time'] ?? [];
    $directions = $_POST['cond_direction'] ?? [];
    $isActives = $_POST['cond_is_active'] ?? [];
    $specificDates = $_POST['cond_specific_date'] ?? [];
    // Frequency removed from UI — default all rules to "per booking" (0)
    $oncePerLeads = array_fill(0, count($courseTypesPost), '0');
    // Build per-rule statuses from the single global value
    $statuses = array_fill(0, count($courseTypesPost), $globalStatusPost);

    // Migrations now handled centrally in email_templates.php bootstrap.
    // Check which optional queue columns exist for back-queuing INSERT.
    $hasLeadIdQCol = (bool) $db->query("SHOW COLUMNS FROM `email_queue` LIKE 'lead_id'")->fetch();
    $hasTSCol = (bool) $db->query("SHOW COLUMNS FROM `email_queue` LIKE 'trigger_source'")->fetch();
    $hasTStCol = (bool) $db->query("SHOW COLUMNS FROM `email_queue` LIKE 'triggered_status'")->fetch();
    $hasCourseDateQ = (bool) $db->query("SHOW COLUMNS FROM `email_queue` LIKE 'course_date'")->fetch();
    $hasCcQueueCol = (bool) $db->query("SHOW COLUMNS FROM `email_queue` LIKE 'cc_emails'")->fetch();

    // ── BUG FIX: Sync conditions WITHOUT a destructive DELETE ──────────────────
    // The old code did `DELETE FROM email_conditions WHERE template_id=?`, which
    // cascades (fk_queue_condition ON DELETE CASCADE) and wipes every row in
    // email_queue tied to those conditions — including already-sent history.
    // After re-inserting conditions with NEW auto-increment IDs, the dedup check
    // `NOT EXISTS(... WHERE eq.condition_id = ?)` finds nothing, so emails that
    // were already sent get re-queued.
    //
    // Fix: match each submitted condition to an existing one by signature
    // (the natural key: status + course + days + time + direction + once_per_lead).
    // - Existing match  → REUSE its ID, just UPDATE if anything else changed.
    // - No match        → INSERT a new one.
    // - Existing not in form → DELETE only those (cascade then is intentional).
    // This preserves condition IDs for unchanged rules, so email_queue history
    // (sent + pending) stays intact and dedup keeps working.
    // ─────────────────────────────────────────────────────────────────────────
    $sigOf = function (?string $st, ?string $ct, int $d, string $tm, string $dir, int $opl, int $ia, ?string $sd): string {
      return ($st ?? '') . '|' . ($ct ?? '') . '|' . $d . '|' . $tm . '|' . $dir . '|' . $opl . '|' . $ia . '|' . ($sd ?? '');
    };

    // Snapshot existing conditions for this template, indexed by signature.
    $existingStmt = $db->prepare("SELECT * FROM email_conditions WHERE template_id=?");
    $existingStmt->execute([$templateId]);
    $existingBySig = [];
    foreach ($existingStmt->fetchAll() as $exC) {
      $sig = $sigOf(
        $exC['attendance_status'],
        $exC['course_type'],
        (int) $exC['days_after'],
        $exC['send_time'],
        $exC['direction'] ?? 'after',
        (int) ($exC['send_once_per_lead'] ?? 0),
        (int) ($exC['is_active'] ?? 1),
        $exC['specific_date'] ?? null
      );
      // If duplicates exist (legacy data), keep the first; later ones become collateral.
      if (!isset($existingBySig[$sig]))
        $existingBySig[$sig] = $exC;
    }
    $keepIds = []; // IDs of existing conditions we are keeping (matched or just-inserted)

    try {
      foreach ($statuses as $i => $status) {
        $direction = in_array($directions[$i] ?? '', ['after', 'before', 'today', 'immediate', 'on_date'])
          ? $directions[$i]
          : 'after';
        $cDays = in_array($direction, ['immediate', 'today', 'on_date']) ? 0 : max(0, (int) ($daysBefore[$i] ?? 0));
        $cTime = ($direction === 'immediate') ? '00:00:00'
          : (preg_match('/^\d{2}:\d{2}$/', $sendTimes[$i] ?? '') ? $sendTimes[$i] . ':00' : '09:00:00');
        $oncePerLead = ($oncePerLeads[$i] ?? '0') === '1' ? 1 : 0;
        $isActive = ($isActives[$i] ?? '1') === '1' ? 1 : 0;
        $stClean = trim($status) ?: null;
        $ctClean = trim($courseTypesPost[$i] ?? '') ?: null;
        $sdClean = ($direction === 'on_date' && !empty($specificDates[$i])) ? trim($specificDates[$i]) : null;

        $sig = $sigOf($stClean, $ctClean, $cDays, $cTime, $direction, $oncePerLead, $isActive, $sdClean);

        if (isset($existingBySig[$sig])) {
          // Same rule already exists — keep its ID, no DB write needed.
          $keepIds[(int) $existingBySig[$sig]['id']] = true;
          // Consume so the same existing row can't double-match if user duplicated rows in form.
          unset($existingBySig[$sig]);
        } else {
          $db->prepare("INSERT INTO email_conditions(template_id,attendance_status,course_type,days_after,send_time,direction,send_once_per_lead,is_active,specific_date)VALUES(?,?,?,?,?,?,?,?,?)")
            ->execute([$templateId, $stClean, $ctClean, $cDays, $cTime, $direction, $oncePerLead, $isActive, $sdClean]);
          $keepIds[(int) $db->lastInsertId()] = true;
        }
      }

      // Anything left in $existingBySig was removed in this edit — delete those.
      // The CASCADE on these is correct: the user explicitly removed the rule, so
      // its queue history can go too.
      if (!empty($existingBySig)) {
        // array_values() is required: $existingBySig is keyed by signature
        // (a string), and array_map() preserves those keys. PDO's positional
        // `?` placeholders need a 0-indexed sequential array, otherwise some
        // mysqlnd / PDO build combinations throw HY093 "Invalid parameter
        // number" even though the iteration order is correct.
        $delIds = array_values(array_map(fn($r) => (int) $r['id'], $existingBySig));
        $delPh = implode(',', array_fill(0, count($delIds), '?'));
        $db->prepare("DELETE FROM email_conditions WHERE template_id=? AND id IN ({$delPh})")
          ->execute(array_merge([$templateId], $delIds));
      }

      // Reload the post-sync condition set for the back-queueing pass below.
      $newConds = $db->prepare("SELECT * FROM email_conditions WHERE template_id=? ORDER BY id");
      $newConds->execute([$templateId]);
      $newConds = $newConds->fetchAll();
      $queuedCount = 0;

      foreach ($newConds as $cond) {
        if (isset($cond['is_active']) && $cond['is_active'] == 0)
          continue; // Skip paused rules
        $direction = $cond['direction'] ?? 'after';
        $oncePerLead = (bool) ($cond['send_once_per_lead'] ?? false);

        // ── Date clause ─────────────────────────────────────────────────────
        $dateCalc = "1=1";
        $dateParams = [];
        if ($direction === 'before') {
          // Queue any future appointment; scheduled_at (= appt_date - N days) controls actual send time
          $dateCalc = "a.appointment_date > CURDATE()";
          $dateParams = [];
        } elseif ($direction === 'today') {
          $dateCalc = "a.appointment_date = CURDATE()";
        } elseif ($direction === 'on_date') {
          $dateCalc = "1=1";
        } elseif ($direction !== 'immediate') {
          $dateCalc = "a.appointment_date <= DATE_SUB(CURDATE(), INTERVAL ? DAY)";
          $dateParams = [(int) $cond['days_after']];
        }

        // ── NOT EXISTS clause — lead-level or appointment-level ─────────────
        if ($oncePerLead && $hasLeadIdQCol) {
          $notExists = "NOT EXISTS(SELECT 1 FROM email_queue eq WHERE eq.lead_id = l.id AND eq.condition_id = ? AND eq.status IN ('pending','sent'))";
          $neParams = [(int) $cond['id']];
        } else {
          $notExists = "NOT EXISTS(SELECT 1 FROM email_queue eq WHERE eq.appointment_id=a.id AND eq.template_id=? AND eq.condition_id=? AND eq.status IN ('pending','sent'))";
          $neParams = [$templateId, (int) $cond['id']];
        }

        $apptSql = "SELECT a.id, a.appointment_date, a.course_type AS appt_course_type, a.status,
                           a.shipping_status, a.training_location, a.training_address,
                           a.amount_paid, a.payment_method,
                           a.woo_product_name, a.lead_id, a.appointment_time,
                           l.first_name, l.last_name, l.email, l.phone,
                           l.qualification, l.preferred_name, c2.name AS course_name
                    FROM   appointments a
                    JOIN   leads l ON l.id = a.lead_id
                    LEFT   JOIN courses c2 ON c2.id = a.course_id
                    WHERE  l.email IS NOT NULL AND l.email <> ''
                      AND  {$dateCalc}
                      AND  {$notExists}";
        $apptParams = array_merge($dateParams, $neParams);

        // Forward-only scope: a rule applies only to appointments that came into
        // existence at or after the rule's own creation timestamp. This prevents
        // a brand-new rule from sweeping every historical appointment back into
        // the queue. Rules created before this feature shipped will scope to
        // their last-saved created_at (which, post-fix, is stable).
        if (!empty($cond['created_at'])) {
          $apptSql .= " AND a.created_at >= ?";
          $apptParams[] = $cond['created_at'];
        }

        if ($cond['attendance_status']) {
          if ($categoryPost === 'shipping') {
            $apptSql .= " AND a.shipping_status=?";
          } else {
            $apptSql .= " AND a.status=?";
          }
          $apptParams[] = $cond['attendance_status'];
        }
        if ($cond['course_type']) {
          $apptSql .= " AND a.course_type=?";
          $apptParams[] = $cond['course_type'];
        }

        try {
          $apptStmt = $db->prepare($apptSql);
          $apptStmt->execute($apptParams);
          $matched = $apptStmt->fetchAll();
        } catch (PDOException $de) {
          error_log('Query error for condition ' . $cond['id'] . ': ' . $de->getMessage());
          continue;
        }

        foreach ($matched as $appt) {
          try {
            $appt['course_type'] = $appt['appt_course_type'];
            $qBody = replaceTemplateVars($bodyHtml, $appt);
            $qSubject = replaceTemplateVars($subject, $appt);
            $apptDate2 = $appt['appointment_date'];
            $days2 = (int) $cond['days_after'];
            $sTime2 = $cond['send_time'] ?: '09:00:00';
            if ($direction === 'immediate') {
              $schedAt = date('Y-m-d H:i:s');
            } elseif ($direction === 'on_date' && !empty($cond['specific_date'])) {
              $schedAt = $cond['specific_date'] . ' ' . $sTime2;
            } elseif ($direction === 'before') {
              $schedAt = date('Y-m-d', strtotime($apptDate2 . ' -' . $days2 . ' days')) . ' ' . $sTime2;
            } elseif ($direction === 'after') {
              $schedAt = date('Y-m-d', strtotime($apptDate2 . ' +' . $days2 . ' days')) . ' ' . $sTime2;
            } elseif ($direction === 'today') {
              $schedAt = $apptDate2 . ' ' . $sTime2;
            } else {
              $schedAt = date('Y-m-d H:i:s');
            }
            $rEmail = !empty($toEmail) ? $toEmail : $appt['email'];
            $rName = trim($appt['first_name'] . ' ' . $appt['last_name']);

            $insertCols = ['template_id', 'appointment_id', 'condition_id', 'recipient_email', 'recipient_name', 'subject', 'body_html', 'status', 'scheduled_at'];
            $insertVals = [$templateId, (int) $appt['id'], (int) $cond['id'], $rEmail, $rName, $qSubject, $qBody, 'pending', $schedAt];
            if ($hasLeadIdQCol && isset($appt['lead_id'])) {
              $insertCols[] = 'lead_id';
              $insertVals[] = (int) $appt['lead_id'];
            }
            if ($hasTSCol) {
              $insertCols[] = 'trigger_source';
              $insertVals[] = 'cron';
            }
            if ($hasTStCol) {
              $insertCols[] = 'triggered_status';
              $insertVals[] = $appt['status'];
            }
            if ($hasCourseDateQ && !empty($appt['appointment_date'])) {
              $insertCols[] = 'course_date';
              $insertVals[] = $appt['appointment_date'];
            }
            if ($hasCcQueueCol) {
              if ($ccEnabled && $ccEmails !== '[]' && $ccEmails !== '') {
                $insertCols[] = 'cc_emails';
                $insertVals[] = $ccEmails;
              }
              if ($bccEnabled && $bccEmails !== '[]' && $bccEmails !== '') {
                $insertCols[] = 'bcc_emails';
                $insertVals[] = $bccEmails;
              }
            }

            $ph = implode(',', array_fill(0, count($insertVals), '?'));
            $cs = implode(',', $insertCols);
            $db->prepare("INSERT INTO email_queue ({$cs}) VALUES ({$ph})")->execute($insertVals);
            $queuedCount++;
          } catch (PDOException $qe) {
            error_log('Error queuing email for appointment ' . $appt['id'] . ': ' . $qe->getMessage());
          }
        }
      }

      if ($templateId && $hasCcQueueCol) {
        try {
          $db->prepare("UPDATE email_queue SET cc_emails=?, bcc_emails=? WHERE template_id=? AND status='pending'")
             ->execute([
                ($ccEnabled && $ccEmails !== '[]' && $ccEmails !== '') ? $ccEmails : null,
                ($bccEnabled && $bccEmails !== '[]' && $bccEmails !== '') ? $bccEmails : null,
                $templateId
             ]);
        } catch (Throwable $e) {
          error_log('Error updating pending emails with new CC/BCC: ' . $e->getMessage());
        }
      }

      $msg = $templateId ? 'Template saved.' : 'Template created.';
      if ($queuedCount > 0)
        $msg .= " {$queuedCount} lead(s) queued for sending.";
      setFlash('success', $msg);
      error_log("Template save completed successfully. Template ID: {$templateId}, Queued: {$queuedCount}");
      header('Location: email_template_edit.php?id=' . $templateId);
      exit;

    } catch (Throwable $e) {
      error_log('Critical error in automation rule processing: ' . $e->getMessage());
      setFlash('error', 'Error processing automation rules: ' . substr($e->getMessage(), 0, 100));
      header('Location: email_template_edit.php?id=' . $templateId);
      exit;
    }
  }
  $template = ['title' => $title, 'subject' => $subject, 'from_name' => $fromName, 'from_email' => $fromEmail, 'reply_to_email' => $replyTo, 'to_email' => $toEmail, 'body_html' => $bodyHtml, 'is_active' => $isActive, 'attachments' => null, 'receiver_type' => $receiverType, 'receiver_other_emails' => $receiverOtherEmails, 'cc_enabled' => $ccEnabled, 'cc_emails' => $ccEmails, 'bcc_enabled' => $bccEnabled, 'bcc_emails' => $bccEmails, 'attach_invoice_pdf' => $attachInvoicePdf];
  foreach (($errors ?? []) as $e)
    setFlash('error', $e);
}

$courseTypes = ['Training Only', 'Training + Equipment', 'Equipment Only', 'Online'];
$attendanceStatuses = ['pending' => 'Pending', 'paid' => 'Paid', 'confirmed' => 'Confirmed', 'attended' => 'Attended', 'cancelled' => 'Cancelled', 'refunded' => 'Refunded', 'no-show' => 'No Show'];
$leadStatuses = function_exists('getLeadStatuses') ? getLeadStatuses() : ['new' => 'New', 'enrolled' => 'Enrolled', 'closed' => 'Closed'];
$orderLeadStatuses = function_exists('getOrderLeadStatuses') ? getOrderLeadStatuses() : ['pending' => 'Pending', 'failed' => 'Failed', 'enrolled' => 'Enrolled', 'refunded' => 'Refunded', 'closed' => 'Closed'];
$orderStatuses = function_exists('getOrderStatuses') ? getOrderStatuses() : ['pending' => 'Pending', 'processing' => 'Processing', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'refunded' => 'Refunded', 'failed' => 'Failed', 'on-hold' => 'On Hold'];
$existingAttachments = json_decode($template['attachments'] ?? '[]', true) ?: [];
$rcvrType = $template['receiver_type'] ?? 'customer';
$rcvrOtherEmails = json_decode($template['receiver_other_emails'] ?? '[]', true) ?: [];
$ccEnabled = (int) ($template['cc_enabled'] ?? 0);
$ccEmailsList = json_decode($template['cc_emails'] ?? '[]', true) ?: [];
$bccEnabled = (int) ($template['bcc_enabled'] ?? 0);
$bccEmailsList = json_decode($template['bcc_emails'] ?? '[]', true) ?: [];
$attachInvoicePdf = (int) ($template['attach_invoice_pdf'] ?? 0);

renderHeader($templateId ? 'Edit Email Template' : 'Add Email Template', 'email-automation');
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/dracula.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/htmlmixed/htmlmixed.min.js"></script>

<style>
  :root {
    --navy: #0f172a;
    --slate: #334155;
    --muted: #64748b;
    --border: #e2e8f0;
    --bg: #f8fafc;
    --teal: #0d9488;
  }

  * {
    box-sizing: border-box;
  }

  html,
  body {
    margin: 0;
    padding: 0;
    overflow: hidden;
    height: 100%;
  }

  .app-wrap {
    display: flex;
    flex-direction: column;
    height: calc(100vh - 64px);
    background: var(--bg);
  }

  .stepper {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 0 20px;
    background: white;
    border-bottom: 1px solid var(--border);
    flex-shrink: 0;
    height: 56px;
  }

  .step-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 12px;
    background: transparent;
    border: none;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    color: var(--muted);
    cursor: pointer;
    transition: all .2s;
  }

  .step-item:hover {
    background: var(--bg);
  }

  .step-item.active {
    background: #f0fdfa;
    color: var(--teal);
  }

  .step-dot {
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--bg);
    border: 1.5px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 10px;
    color: var(--muted);
  }

  .step-item.active .step-dot {
    background: var(--teal);
    border-color: var(--teal);
    color: white;
  }

  .stepper-nav {
    display: flex;
    gap: 8px;
    align-items: center;
  }

  .stepper-right {
    margin-left: auto;
    display: flex;
    gap: 10px;
    align-items: center;
  }

  .content {
    flex: 1;
    display: flex;
    flex-direction: column;
    padding: 16px;
    overflow: hidden;
  }

  .panel {
    display: none;
    flex: 1;
    flex-direction: column;
    background: white;
    border: 1px solid var(--border);
    border-radius: 8px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
    overflow: hidden;
  }

  .panel.active {
    display: flex;
  }

  .panel-body {
    flex: 1;
    overflow-y: auto;
    padding: 24px;
  }

  #panel-2 .panel-body {
    display: flex;
    flex-direction: column;
    padding: 16px;
  }

  .panel-footer {
    padding: 14px 20px;
    border-top: 1px solid var(--border);
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: var(--bg);
    flex-shrink: 0;
  }

  .form-group {
    margin-bottom: 16px;
  }

  .form-group label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    color: var(--navy);
    margin-bottom: 6px;
  }

  .form-group input,
  .form-group textarea {
    width: 100%;
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: 6px;
    font-size: 13px;
    transition: border-color .15s;
  }

  .form-group input:focus {
    border-color: var(--teal);
    outline: none;
  }

  .grid-2 {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
  }

  .sec-label {
    font-size: 11px;
    font-weight: 700;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: .05em;
    margin: 20px 0 10px;
    padding-bottom: 4px;
    border-bottom: 1px solid var(--bg);
  }

  .toggle-switch {
    display: inline-flex;
    align-items: center;
    gap: 12px;
    cursor: pointer;
    user-select: none;
    padding: 10px 0;
  }

  .toggle-switch input[type="checkbox"] {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
    pointer-events: none;
  }

  .toggle-track {
    width: 44px;
    height: 24px;
    background: #cbd5e1;
    border-radius: 12px;
    position: relative;
    transition: background .2s;
    flex-shrink: 0;
  }

  .toggle-switch input[type="checkbox"]:checked~.toggle-track {
    background: var(--teal);
  }

  .toggle-track::after {
    content: '';
    position: absolute;
    width: 18px;
    height: 18px;
    background: white;
    border-radius: 50%;
    top: 3px;
    left: 3px;
    transition: transform .2s;
    box-shadow: 0 1px 3px rgba(0, 0, 0, .2);
  }

  .toggle-switch input[type="checkbox"]:checked~.toggle-track::after {
    transform: translateX(20px);
  }

  .toggle-label {
    font-size: 14px;
    font-weight: 600;
    color: var(--navy);
  }

  .toggle-state {
    font-size: 12px;
    font-weight: 600;
    color: var(--muted);
    display: block;
  }

  .sender-card {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px;
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: 8px;
  }

  .sender-avatar {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: var(--teal);
    color: white;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
  }

  .sender-info {
    flex: 1;
    min-width: 0;
  }

  .sender-name {
    font-size: 13px;
    font-weight: 600;
    color: var(--navy);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .sender-email {
    font-size: 12px;
    color: var(--muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .sender-edit {
    display: none;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    padding: 16px;
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: 0 0 8px 8px;
    margin-top: -4px;
  }

  .sender-edit.open {
    display: grid;
  }

  .editor-controls {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 12px;
    flex-wrap: wrap;
    gap: 10px;
  }

  .editor-toolbar {
    display: flex;
    gap: 6px;
  }

  .editor-tabs {
    display: flex;
    background: var(--bg);
    padding: 3px;
    border-radius: 8px;
    border: 1px solid var(--border);
  }

  .ed-tab {
    padding: 6px 16px;
    border: none;
    background: transparent;
    font-size: 12px;
    font-weight: 600;
    color: var(--muted);
    cursor: pointer;
    border-radius: 6px;
    transition: all .2s;
  }

  .ed-tab.active {
    background: white;
    color: var(--teal);
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.1);
  }

  .ed-frame,
  .prev-frame {
    flex: 1;
    display: none;
    flex-direction: column;
    border: 1px solid var(--border);
    border-radius: 8px;
    overflow: hidden;
    min-height: 300px;
  }

  .ed-frame.active,
  .prev-frame.active {
    display: flex;
  }

  .ed-bar,
  .prev-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: #1e1f29;
    padding: 8px 16px;
    border-bottom: 1px solid #343746;
  }

  .ed-bar span,
  .prev-bar span {
    font-size: 11px;
    color: #6272a4;
    font-family: ui-monospace, monospace;
  }

  .CodeMirror {
    flex: 1;
    height: 100% !important;
    font-size: 13px;
  }

  .prev-scroll {
    flex: 1;
    overflow: auto;
    display: block;
    padding: 0;
    background: #f1f5f9;
  }

  .prev-if {
    border: none;
    background: white;
    display: block;
    margin: 0 auto;
  }

  .prev-if.web {
    width: 100%;
    height: 100%;
  }

  .prev-if.mobile {
    width: 375px;
    height: 667px;
    margin: 40px auto;
    outline: 12px solid #1e293b;
    border-radius: 32px;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.15);
  }

  /* Flexbox Layout for the Automation Rules to keep them on one line */
  .cond-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .cond-item {
    display: flex;
    flex-direction: row;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 16px;
    padding: 16px;
    background: #ffffff;
    border: 1px solid var(--border);
    border-radius: 8px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
    transition: all 0.2s;
  }

  .cond-item:hover {
    border-color: var(--teal);
    box-shadow: 0 4px 8px rgba(0, 0, 0, 0.04);
  }

  /* Rule meta strip — sits as a full-width row above the field controls.
     Same component used for both saved (with timestamp) and unsaved (yellow dot)
     states; only the dot color and text differ. */
  .cond-meta {
    flex: 0 0 100%;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    margin: -4px 0 4px;
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 6px;
    font-size: 12px;
    color: var(--muted);
    line-height: 1.4;
  }

  .cond-meta strong {
    color: var(--slate);
    font-weight: 600;
  }

  .cond-meta-dot {
    flex-shrink: 0;
    width: 8px;
    height: 8px;
    border-radius: 50%;
  }

  .cond-meta-dot--saved {
    background: var(--teal);
  }

  .cond-meta-dot--unsaved {
    background: #f59e0b;
  }

  .cond-meta-sep {
    color: var(--border);
  }

  .cond-field-group {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
    /* Prevent flex blowouts */
  }

  /* .cond-field-group.cond-days-group {
    flex: 0 0 80px;
  } */

  .cond-field-group.cond-time-group {
    flex: 0 0 140px;
  }

  .cond-label {
    font-size: 10px;
    font-weight: 700;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: 0.05em;
    white-space: nowrap;
  }

  .cond-item select,
  .cond-item input {
    width: 100%;
    height: 36px;
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: 6px;
    font-size: 13px;
    background-color: var(--bg);
    box-sizing: border-box;
  }

  .cond-item select:focus,
  .cond-item input:focus {
    outline: none;
    border-color: var(--teal);
    background-color: white;
  }

  .cond-timing-wrap {
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;
  }

  .cond-rm {
    flex: 0 0 auto;
    background: #fee2e2;
    color: #ef4444;
    border: none;
    width: 36px;
    height: 36px;
    border-radius: 6px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
    transition: all 0.2s;
    margin: 0;
  }

  .cond-rm:hover {
    background: #fecaca;
    color: #dc2626;
  }

  .var-dropdown {
    position: relative;
  }

  .var-menu {
    display: none;
    position: absolute;
    top: 100%;
    left: 0;
    background: white;
    border: 1px solid var(--border);
    border-radius: 8px;
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
    min-width: 180px;
    z-index: 50;
    padding: 6px;
    margin-top: 6px;
  }

  .var-menu.open {
    display: block;
  }

  .var-menu button {
    display: block;
    width: 100%;
    padding: 8px 12px;
    text-align: left;
    border: none;
    background: transparent;
    font-size: 12px;
    border-radius: 4px;
    cursor: pointer;
  }

  .var-menu button:hover {
    background: var(--bg);
    color: var(--teal);
  }

  .same-sender-wrap {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin-top: 8px;
    font-size: 12px;
    color: var(--slate);
    cursor: pointer;
    width: fit-content;
  }

  .same-sender-wrap input {
    width: 16px;
    height: 16px;
    cursor: pointer;
    accent-color: var(--teal);
  }

  @media(max-width: 1024px) {
    .cond-item {
      flex-wrap: wrap;
    }

    .cond-field-group {
      flex: 1 1 calc(50% - 16px);
    }

    .cond-field-group.cond-days-group {
      flex: 1 1 calc(50% - 16px);
    }

    .cond-field-group.cond-time-group {
      flex: 1 1 calc(50% - 16px);
    }
  }

  /* Tag input */
  .tag-input-wrap {
    border: 1px solid var(--border);
    border-radius: 8px;
    background: white;
    padding: 6px 8px;
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    min-height: 38px;
    cursor: text;
  }

  .tag-input-wrap:focus-within {
    border-color: var(--teal);
    box-shadow: 0 0 0 3px rgba(20, 184, 166, .15);
  }

  .tag-chips {
    display: contents;
  }

  .tag-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #f0fdfa;
    border: 1px solid #6ee7b7;
    border-radius: 6px;
    padding: 2px 8px;
    font-size: 12px;
    font-weight: 600;
    color: #134e4a;
    white-space: nowrap;
  }

  .tag-remove {
    background: none;
    border: none;
    cursor: pointer;
    color: #5eead4;
    font-size: 14px;
    line-height: 1;
    padding: 0;
    margin-left: 2px;
  }

  .tag-remove:hover {
    color: #ef4444;
  }

  .tag-text-input {
    border: none;
    outline: none;
    font-size: 13px;
    flex: 1;
    min-width: 180px;
    padding: 2px 4px;
    background: transparent;
    color: var(--navy);
  }
</style>

<form method="POST" enctype="multipart/form-data" id="email-form">
  <input type="hidden" name="from_email" id="hidden_from_email" value="<?= clean($template['from_email'] ?? '') ?>">
  <input type="hidden" name="reply_to_email" id="hidden_reply_to_email"
    value="<?= clean($template['reply_to_email'] ?? '') ?>">
  <input type="hidden" name="to_email" id="hidden_to_email" value="<?= clean($template['to_email'] ?? '') ?>">

  <div class="app-wrap">
    <div class="stepper">
      <div class="stepper-nav">
        <button type="button" class="step-item active" onclick="gotoStep(1)">
          <span class="step-dot">1</span> Identity &amp; Sender
        </button>
        <button type="button" class="step-item" onclick="gotoStep(2)">
          <span class="step-dot">2</span> Template Content
        </button>
        <button type="button" class="step-item" onclick="gotoStep(3)">
          <span class="step-dot">3</span> Automation &amp; Rules
        </button>
      </div>
      <div class="stepper-right">
        <a href="email_templates.php" class="btn btn-outline-secondary btn-sm">Cancel</a>
        <button type="submit" class="btn btn-teal btn-sm" style="background:var(--teal);color:white;border:none">
          <?= $templateId ? 'Save Changes' : 'Create Template' ?>
        </button>
      </div>
    </div>

    <div class="content">
      <!-- PANEL 1: Identity & Sender -->
      <div class="panel active" id="panel-1">
        <div class="panel-body">
          <label class="toggle-switch" id="active-toggle">
            <input type="checkbox" name="is_active" id="active" value="1" <?= ($template['is_active'] ?? 1) ? 'checked' : '' ?> onchange="updateActiveLabel(this)">
            <span class="toggle-track"></span>
            <span class="toggle-label-wrap">
              <span class="toggle-label">Template is Active</span>
              <span class="toggle-state"
                id="active-state"><?= ($template['is_active'] ?? 1) ? 'Enabled' : 'Disabled' ?></span>
            </span>
          </label>

          <div class="sec-label">Identity</div>
          <div class="grid-2">
            <div class="form-group">
              <label>Internal Title *</label>
              <input type="text" name="title" id="field-title" value="<?= clean($template['title'] ?? '') ?>"
                placeholder="e.g. Attendance Confirmation">
            </div>
            <div class="form-group">
              <label>Email Subject *</label>
              <input type="text" name="subject" id="field-subject" value="<?= clean($template['subject'] ?? '') ?>"
                placeholder="Your course details for {{CourseDate}}">
            </div>
          </div>

          <div class="sec-label">Sender Configuration</div>
          <div class="sender-card">
            <div class="sender-avatar">👤</div>
            <div class="sender-info">
              <div class="sender-name profile-name">
                <?= clean($template['from_name'] ?: ($emailCfg['sender_name'] ?? 'Excel Hearing')) ?></div>
              <div class="sender-email profile-email">
                <?= clean($template['from_email'] ?: ($emailCfg['sender_email'] ?? 'info@excelhearing.co.uk')) ?>
              </div>
            </div>
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="toggleSender()" id="edit-btn"
              style="flex-shrink: 0;">Edit Details</button>
          </div>

          <div class="sender-edit" id="sender-edit">
            <div class="form-group">
              <label>From Name</label>
              <input type="text" name="from_name" id="ui_from_name" value="<?= clean($template['from_name'] ?? '') ?>"
                placeholder="Excel Hearing" oninput="updateSender()">
            </div>
            <div class="form-group">
              <label>From Email</label>
              <input type="text" id="ui_from_email" value="<?= clean($template['from_email'] ?? '') ?>"
                placeholder="info@excelhearing.co.uk"
                oninput="document.getElementById('hidden_from_email').value=this.value;updateSender()">
            </div>
          </div>

          <div class="grid-2" style="margin-top:20px">
            <div class="form-group">
              <label>Reply-To Address</label>
              <?php $sameSender = (clean($template['reply_to_email'] ?? '') === clean($template['from_email'] ?? '') && !empty($template['from_email'])); ?>
              <input type="text" id="ui_reply_to" value="<?= clean($template['reply_to_email'] ?? '') ?>"
                placeholder="info@excelhearing.co.uk" <?= $sameSender ? 'readonly' : '' ?>
                style="<?= $sameSender ? 'background:#f1f5f9;color:var(--muted);cursor:not-allowed;' : '' ?>"
                oninput="document.getElementById('hidden_reply_to_email').value=this.value">

              <div style="display:block">
                <label class="same-sender-wrap">
                  <input type="checkbox" id="same-sender" <?= $sameSender ? 'checked' : '' ?>
                    onchange="syncReply(this.checked)">
                  <span>Same as sender</span>
                </label>
              </div>
            </div>
            <div class="form-group">
              <label>Test Override Email (Optional)</label>
              <input type="text" id="to_email" value="<?= clean($template['to_email'] ?? '') ?>"
                placeholder="Always send to this email for testing"
                oninput="document.getElementById('hidden_to_email').value=this.value">
            </div>
          </div>

          <!-- Receiver Configuration -->
          <div class="sec-label">Receiver Configuration</div>
          <div style="display:flex;flex-direction:column;gap:12px;margin-bottom:4px">

            <!-- To Receiver -->
            <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:16px 20px">
              <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">
                <div style="min-width:200px">
                  <div
                    style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--navy);margin-bottom:6px">
                    To Receiver</div>
                  <select name="receiver_type" id="receiver-type-select"
                    style="width:100%;height:38px;padding:8px 12px;border:1px solid var(--border);border-radius:8px;font-size:13px;font-weight:600;background:white;color:var(--navy)"
                    onchange="toggleReceiverOther(this.value)">
                    <option value="customer" <?= $rcvrType === 'customer' ? 'selected' : '' ?>>Customer</option>
                    <option value="other" <?= $rcvrType === 'other' ? 'selected' : '' ?>>Other</option>
                  </select>
                </div>
                <div id="receiver-other-wrap"
                  style="flex:1;min-width:260px;<?= $rcvrType === 'other' ? '' : 'display:none' ?>">
                  <div
                    style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--navy);margin-bottom:6px">
                    Email Addresses</div>
                  <div class="tag-input-wrap" id="rcvr-tags-wrap">
                    <div class="tag-chips" id="rcvr-chips">
                      <?php foreach ($rcvrOtherEmails as $em): ?>
                        <span class="tag-chip"><?= htmlspecialchars($em) ?><button type="button" class="tag-remove"
                            onclick="removeTag(this,'rcvr')">×</button></span>
                      <?php endforeach; ?>
                    </div>
                    <input type="text" id="rcvr-input" placeholder="Type email & press Enter or comma…"
                      class="tag-text-input" onkeydown="handleTagKey(event,'rcvr')" onblur="commitTag('rcvr')">
                  </div>
                  <input type="hidden" name="receiver_other_emails" id="rcvr-hidden"
                    value="<?= htmlspecialchars(json_encode($rcvrOtherEmails)) ?>">
                </div>
              </div>
            </div>

            <!-- CC -->
            <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:14px 20px">
              <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;min-width:140px">
                  <input type="checkbox" name="cc_enabled" id="cc-toggle" value="1" <?= $ccEnabled ? 'checked' : '' ?>
                    onchange="toggleCcBcc('cc',this.checked)" style="width:16px;height:16px;accent-color:var(--teal)">
                  <span style="font-size:13px;font-weight:700;color:var(--navy)">Enable CC</span>
                </label>
                <div id="cc-wrap" style="flex:1;min-width:260px;<?= $ccEnabled ? '' : 'display:none' ?>">
                  <div class="tag-input-wrap" id="cc-tags-wrap">
                    <div class="tag-chips" id="cc-chips">
                      <?php foreach ($ccEmailsList as $em): ?>
                        <span class="tag-chip"><?= htmlspecialchars($em) ?><button type="button" class="tag-remove"
                            onclick="removeTag(this,'cc')">×</button></span>
                      <?php endforeach; ?>
                    </div>
                    <input type="text" id="cc-input" placeholder="Type email & press Enter or comma…"
                      class="tag-text-input" onkeydown="handleTagKey(event,'cc')" onblur="commitTag('cc')">
                  </div>
                  <input type="hidden" name="cc_emails" id="cc-hidden"
                    value="<?= htmlspecialchars(json_encode($ccEmailsList)) ?>">
                </div>
              </div>
            </div>

            <!-- BCC -->
            <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:14px 20px">
              <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;min-width:140px">
                  <input type="checkbox" name="bcc_enabled" id="bcc-toggle" value="1" <?= $bccEnabled ? 'checked' : '' ?>
                    onchange="toggleCcBcc('bcc',this.checked)" style="width:16px;height:16px;accent-color:var(--teal)">
                  <span style="font-size:13px;font-weight:700;color:var(--navy)">Enable BCC</span>
                </label>
                <div id="bcc-wrap" style="flex:1;min-width:260px;<?= $bccEnabled ? '' : 'display:none' ?>">
                  <div class="tag-input-wrap" id="bcc-tags-wrap">
                    <div class="tag-chips" id="bcc-chips">
                      <?php foreach ($bccEmailsList as $em): ?>
                        <span class="tag-chip"><?= htmlspecialchars($em) ?><button type="button" class="tag-remove"
                            onclick="removeTag(this,'bcc')">×</button></span>
                      <?php endforeach; ?>
                    </div>
                    <input type="text" id="bcc-input" placeholder="Type email & press Enter or comma…"
                      class="tag-text-input" onkeydown="handleTagKey(event,'bcc')" onblur="commitTag('bcc')">
                  </div>
                  <input type="hidden" name="bcc_emails" id="bcc-hidden"
                    value="<?= htmlspecialchars(json_encode($bccEmailsList)) ?>">
                </div>
              </div>
            </div>

          </div>
          <!-- /Receiver Configuration -->
        </div>

        <div class="panel-footer">
          <span></span>
          <button type="button" class="btn btn-primary btn-sm" onclick="gotoStep(2)">Next: Content →</button>
        </div>
      </div>

      <!-- PANEL 2: Template Content -->
      <div class="panel" id="panel-2">
        <div class="panel-body">
          <div class="editor-controls">
            <div class="editor-toolbar">
              <div class="var-dropdown">
                <button type="button" class="btn btn-outline-secondary btn-sm" onclick="toggleVars()">Insert Variable
                  ▼</button>
                <div class="var-menu" id="var-menu">
                  <button type="button" onclick="insertVar('{{Name}}');toggleVars()">{{Name}} — Full Name</button>
                  <button type="button"
                    onclick="insertVar('{{PreferredFirstName}}');toggleVars()">{{PreferredFirstName}} — First
                    Name</button>
                  <button type="button" onclick="insertVar('{{Email}}');toggleVars()">{{Email}}</button>
                  <button type="button" onclick="insertVar('{{Phone}}');toggleVars()">{{Phone}}</button>
                  <button type="button" onclick="insertVar('{{CourseName}}');toggleVars()">{{CourseName}}</button>
                  <button type="button" onclick="insertVar('{{CourseType}}');toggleVars()">{{CourseType}}</button>
                  <button type="button" onclick="insertVar('{{CourseDate}}');toggleVars()">{{CourseDate}}</button>
                  <button type="button" onclick="insertVar('{{CourseTime}}');toggleVars()">{{CourseTime}}</button>
                  <button type="button"
                    onclick="insertVar('{{CourseLocation}}');toggleVars()">{{CourseLocation}}</button>
                  <button type="button" onclick="insertVar('{{CourseAddress}}');toggleVars()">{{CourseAddress}}</button>
                  <button type="button"
                    onclick="insertVar('{{AttendanceStatus}}');toggleVars()">{{AttendanceStatus}}</button>
                  <button type="button" onclick="insertVar('{{AmountPaid}}');toggleVars()">{{AmountPaid}}</button>
                  <button type="button" onclick="insertVar('{{PaymentMethod}}');toggleVars()">{{PaymentMethod}}</button>
                  <button type="button" onclick="insertVar('{{Qualification}}');toggleVars()">{{Qualification}}</button>
                  <?php if (!empty($attrVars)): ?>
                    <div style="height:1px;background:var(--border);margin:4px 0"></div>
                    <div
                      style="padding:4px 10px;font-size:10px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:0.07em">
                      Product Attributes</div>
                    <?php foreach ($attrVars as $av): ?>
                      <button type="button"
                        onclick="insertVar('<?= htmlspecialchars($av['var_tag'], ENT_QUOTES) ?>');toggleVars()"><?= htmlspecialchars($av['var_tag']) ?>
                        — <?= htmlspecialchars($av['attr_label']) ?></button>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>
              </div>
              <button type="button" class="btn btn-outline-secondary btn-sm" onclick="insertSample()">Load
                Template</button>
              <button type="button" class="btn btn-outline-secondary btn-sm"
                onclick="document.getElementById('file-input').click()">Attach Files</button>
              <input type="file" id="file-input" name="attachments[]" multiple style="display:none"
                onchange="updateFileCount(this)">

              <!-- Prominent Test Email Button -->
              <button type="button" class="btn btn-sm" onclick="doSend()"
                style="background:var(--teal);color:white;border:none;padding:4px 12px;border-radius:4px;font-weight:600;font-size:12px;margin-left:8px;">
                ✉ Send Test Email
              </button>
            </div>

            <div class="editor-tabs">
              <button type="button" class="ed-tab" onclick="setMode('editor')">HTML Editor</button>
              <button type="button" class="ed-tab active" onclick="setMode('preview')">Live Preview</button>
            </div>
          </div>

          <div class="ed-frame" id="ed-frame">
            <div class="ed-bar">
              <span>EMAIL_BODY.HTML</span>
              <span id="char-count">0 characters</span>
            </div>
            <textarea name="body_html" id="body_html"><?= htmlspecialchars($template['body_html'] ?? '') ?></textarea>
          </div>

          <div class="prev-frame active" id="prev-frame">
            <div class="prev-bar">
              <span>PREVIEW_MODE</span>
            </div>
            <div class="prev-scroll">
              <iframe id="prev-if" class="prev-if web" sandbox="allow-same-origin"></iframe>
            </div>
          </div>

          <div class="grid-2" style="margin-top:16px">
            <div id="file-list">
              <div class="sec-label" style="margin:0 0 8px">Attachments</div>
              <?php if ($existingAttachments): ?>
                <?php foreach ($existingAttachments as $i => $f): ?>
                  <div class="file-item"
                    style="padding:6px 12px;background:var(--bg);border-radius:6px;margin-bottom:4px;display:flex;align-items:center;justify-content:space-between">
                    <span style="font-size:12px">📎 <?= clean($f) ?></span>
                    <a href="?id=<?= $templateId ?>&remove_attachment=<?= $i ?>" class="btn btn-sm text-danger"
                      onclick="return confirm('Remove this file?')" style="padding:0">✕</a>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
              <div id="new-files-count" style="font-size:11px;color:var(--teal);font-weight:600"></div>
            </div>
          </div>
        </div>

        <div class="panel-footer">
          <button type="button" class="btn btn-outline-secondary btn-sm" onclick="gotoStep(1)">← Back</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="gotoStep(3)">Next: Automation →</button>
        </div>
      </div>

      <!-- PANEL 3: Automation & Rules -->
      <div class="panel" id="panel-3">
        <div class="panel-body">
          <!-- Source & Trigger Configuration -->
          <div style="display:flex; gap:16px; margin-bottom:20px; flex-wrap:wrap">

            <!-- Source Category -->
            <div
              style="flex:1; min-width:300px; background:#f8fafc; border:1px solid var(--border); border-radius:10px; padding:16px 20px;">
              <div style="display:flex; flex-direction:column; gap:10px">
                <div>
                  <div
                    style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--navy); margin-bottom:4px">
                    Source Category</div>
                  <p style="margin:0; font-size:12px; color:var(--slate); line-height:1.4">Determines the trigger source
                    for this template.</p>
                </div>
                <select name="category" id="category-dropdown"
                  style="width:100%; height:38px; padding:8px 12px; border:1px solid var(--border); border-radius:8px; font-size:13px; font-weight:600; background:white; color:var(--navy)"
                  onchange="updateStatusOptions(this.value)">
                  <option value="" <?= !$category ? 'selected' : '' ?>>Select Source</option>
                  <option value="forms" <?= $category === 'forms' ? 'selected' : '' ?>>Form Leads</option>
                  <option value="orders" <?= $category === 'orders' ? 'selected' : '' ?>>Order Leads</option>
                  <option value="schedule" <?= $category === 'schedule' ? 'selected' : '' ?>>Schedule</option>
                  <option value="shipping" <?= $category === 'shipping' ? 'selected' : '' ?>>Shipping</option>
                </select>
              </div>
            </div>

            <!-- Global status selector -->
            <div
              style="flex:1; min-width:300px; background:#f0fdfa; border:1px solid #ccfbf1; border-radius:10px; padding:16px 20px;">
              <div style="display:flex; flex-direction:column; gap:10px">
                <div>
                  <div id="status-trigger-label"
                    style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--teal); margin-bottom:4px">
                    <?= $category === 'shipping' ? 'Shipping Status Trigger' : ($category === 'orders' ? 'Lead Status Trigger' : 'Booking Status Trigger') ?></div>
                  <p style="margin:0; font-size:12px; color:#134e4a; line-height:1.4">Rules below fire when a
                    <?= $category === 'shipping' ? 'shipping' : ($category === 'orders' ? 'lead' : 'booking') ?> reaches this status.</p>
                </div>
                <div>
                  <select name="cond_status" id="global-status"
                    style="width:100%; height:38px; padding:8px 12px; border:1px solid #6ee7b7; border-radius:8px; font-size:13px; font-weight:600; background:white; color:var(--navy)">
                    <?php if (!$category): ?>
                      <option value="">Select Source First</option>
                    <?php else: ?>
                      <option value="">Select Trigger</option>
                      <?php
                      $shippingStatuses = ['pending' => 'Pending', 'processing' => 'Processing', 'shipped' => 'Shipped', 'delivered' => 'Delivered', 'returned' => 'Returned'];
                      if ($category === 'forms')
                        $statusesToRender = $leadStatuses;
                      elseif ($category === 'orders')
                        $statusesToRender = $orderLeadStatuses;
                      elseif ($category === 'shipping')
                        $statusesToRender = $shippingStatuses;
                      else
                        $statusesToRender = $attendanceStatuses;
                      foreach ($statusesToRender as $v => $l):
                        ?>
                        <option value="<?= $v ?>" <?= $globalStatus === $v ? 'selected' : '' ?>><?= $l ?></option>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </select>
                  <div id="status-note" style="font-size:10px; color:var(--muted); margin-top:4px">
                    <?php
                    if ($category === 'schedule')
                      echo 'Appointment/booking statuses';
                    elseif ($category === 'forms')
                      echo 'Lead statuses (Form Leads category)';
                    elseif ($category === 'orders')
                      echo 'Lead statuses (Order Leads category)';
                    elseif ($category === 'shipping')
                      echo 'Shipping statuses (Shipping category)';
                    else
                      echo 'Select a source category first';
                    ?>
                  </div>
                </div>
              </div>
            </div>

          </div>

          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
            <div>
              <h3 style="margin:0;font-size:16px;color:var(--navy);font-weight:700">Timing Rules</h3>
              <p style="margin:4px 0 0;font-size:12px;color:var(--muted)">Add one or more rules defining when to send
                for the status above.</p>
            </div>
            <button type="button" class="btn btn-teal btn-sm" onclick="addCond()" id="add-cond-btn"
              style="background:var(--teal);color:white;border:none;padding:8px 16px;border-radius:8px;font-weight:600">
              + Add Rule
            </button>
          </div>

          <div class="cond-list" id="cond-list">
            <?php if ($conditions): ?>
              <?php foreach ($conditions as $c): ?>
                <div class="cond-item">
                  <?php if (!empty($c['created_at'])): ?>
                    <div class="cond-meta">
                      <span class="cond-meta-dot cond-meta-dot--saved"></span>
                      <span>Rule created: <strong><?= formatDateTime($c['created_at']) ?></strong></span>
                      <span class="cond-meta-sep">·</span>
                      <span title="This rule only applies to appointments created after this date">applies forward only</span>
                    </div>
                  <?php endif; ?>
                  <?php $isLeadCat = ($category === 'forms' || $category === 'orders' || $category === 'shipping'); ?>
                  <div class="cond-field-group cond-course-type-group" <?= $isLeadCat ? ' style="display:none"' : '' ?>>
                    <span class="cond-label">Course Type</span>
                    <select name="cond_course_type[]">
                      <option value="">Any Type</option>
                      <?php foreach ($courseTypes as $t): ?>
                        <option value="<?= $t ?>" <?= $c['course_type'] === $t ? 'selected' : '' ?>><?= $t ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="cond-field-group">
                    <span class="cond-label">Trigger</span>
                    <div class="cond-timing-wrap">
                      <select name="cond_direction[]" style="width:100%" onchange="toggleTimingFields(this)">
                        <?php if ($isLeadCat): ?>
                          <option value="after" <?= ($c['direction'] ?? 'after') === 'after' ? 'selected' : '' ?>>Days After the
                            Submission</option>
                          <option value="immediate" <?= ($c['direction'] ?? 'after') === 'immediate' ? 'selected' : '' ?>>
                            Immediately</option>
                          <option value="on_date" <?= ($c['direction'] ?? 'after') === 'on_date' ? 'selected' : '' ?>>On a
                            Specific Date</option>
                          <?php if (($c['direction'] ?? 'after') === 'before'): ?>
                            <option value="before" selected>Days Before Course</option>
                          <?php endif; ?>
                        <?php else: ?>
                          <option value="after" <?= ($c['direction'] ?? 'after') === 'after' ? 'selected' : '' ?>>Days After the
                            Course Date</option>
                          <option value="before" <?= ($c['direction'] ?? 'after') === 'before' ? 'selected' : '' ?>>Days Before
                            the Course Date</option>
                          <option value="today" <?= ($c['direction'] ?? 'after') === 'today' ? 'selected' : '' ?>>On the Course
                            Date</option>
                          <option value="immediate" <?= ($c['direction'] ?? 'after') === 'immediate' ? 'selected' : '' ?>>
                            Immediately</option>
                          <option value="on_date" <?= ($c['direction'] ?? 'after') === 'on_date' ? 'selected' : '' ?>>On a
                            Specific Date</option>
                        <?php endif; ?>
                      </select>
                    </div>
                  </div>
                  <div class="cond-field-group cond-days-group"
                    style="<?= in_array($c['direction'] ?? 'after', ['immediate', 'today', 'on_date']) ? 'display:none' : 'display:flex' ?>">
                    <span
                      class="cond-label cond-days-label"><?= ($c['direction'] ?? 'after') === 'before' ? 'Days Before Course' : ($isLeadCat ? 'Days After Submission' : 'Days After Course') ?></span>
                    <input type="number" name="cond_days[]" value="<?= (int) $c['days_after'] ?>" min="0" max="365">
                  </div>
                  <div class="cond-field-group cond-date-group"
                    style="<?= ($c['direction'] ?? 'after') === 'on_date' ? 'display:flex' : 'display:none' ?>">
                    <span class="cond-label">Specific Date</span>
                    <input type="date" name="cond_specific_date[]"
                      value="<?= htmlspecialchars($c['specific_date'] ?? '') ?>">
                  </div>
                  <div class="cond-field-group cond-time-group"
                    style="<?= ($c['direction'] ?? 'after') === 'immediate' ? 'display:none' : 'display:flex' ?>">
                    <span class="cond-label">Time of Day</span>
                    <input type="time" name="cond_time[]" value="<?= htmlspecialchars(substr($c['send_time'], 0, 5)) ?>">
                  </div>
                  <div class="cond-field-group" style="flex:0 0 90px">
                    <span class="cond-label">Rule</span>
                    <input type="hidden" name="cond_is_active[]" value="<?= ($c['is_active'] ?? 1) ? '1' : '0' ?>"
                      class="is-active-val">
                    <button type="button" class="is-active-btn" onclick="toggleIsActive(this)"
                      style="height:36px;width:100%;border:1px solid <?= ($c['is_active'] ?? 1) ? '#6ee7b7' : '#fca5a5' ?>;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;background:<?= ($c['is_active'] ?? 1) ? '#d1fae5' : '#fee2e2' ?>;color:<?= ($c['is_active'] ?? 1) ? '#065f46' : '#991b1b' ?>">
                      <?= ($c['is_active'] ?? 1) ? 'Active' : 'Paused' ?>
                    </button>
                  </div>
                  <button type="button" class="cond-rm" onclick="removeCond(this)" title="Remove Rule">✕</button>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <div id="no-cond"
                style="padding:50px;text-align:center;background:white;border:2px dashed var(--border);border-radius:16px;color:var(--muted)">
                <div style="font-size:32px;margin-bottom:12px">⏳</div>
                <p style="font-weight:600;margin:0">No timing rules yet.</p>
                <p style="font-size:12px;margin:8px 0 0">Select a status above, then click "+ Add Rule" to define when
                  emails send.</p>
              </div>
            <?php endif; ?>
          </div>

          <!-- Attach Invoice PDF toggle -->
          <div style="margin-top:20px;padding:16px 20px;background:white;border:1px solid var(--border);border-radius:10px">
            <label style="display:flex;align-items:center;gap:14px;cursor:pointer;margin:0">
              <span style="position:relative;display:inline-block;width:44px;height:24px;flex-shrink:0">
                <input type="checkbox" name="attach_invoice_pdf" id="attach-invoice-pdf-toggle" value="1"
                       <?= $attachInvoicePdf ? 'checked' : '' ?>
                       style="opacity:0;width:0;height:0;position:absolute">
                <span class="invpdf-slider" style="position:absolute;inset:0;background:<?= $attachInvoicePdf ? 'var(--teal)' : '#cbd5e1' ?>;border-radius:24px;transition:.2s"></span>
                <span class="invpdf-knob"   style="position:absolute;top:2px;left:<?= $attachInvoicePdf ? '22px' : '2px' ?>;width:20px;height:20px;background:white;border-radius:50%;transition:.2s;box-shadow:0 1px 3px rgba(0,0,0,0.15)"></span>
              </span>
              <div style="flex:1;min-width:0">
                <div style="font-size:13px;font-weight:700;color:var(--navy);display:flex;align-items:center;gap:8px">
                  Attach Invoice PDF
                  <span style="font-size:10px;font-weight:600;color:var(--teal);background:#ccfbf1;padding:2px 6px;border-radius:4px;letter-spacing:0.04em;text-transform:uppercase">Order data</span>
                </div>
                <div style="font-size:12px;color:var(--muted);margin-top:3px;line-height:1.5">
                  When enabled, an invoice PDF is generated for the matched order/lead using the
                  <a href="settings.php?tab=invoice" target="_blank" style="color:var(--teal);text-decoration:none;font-weight:600">Invoice Template</a>
                  in CRM Settings, and attached to every email this template sends.
                </div>
              </div>
            </label>
          </div>

          <div
            style="margin-top:14px;padding:14px 16px;background:#f8fafc;border:1px solid var(--border);border-radius:10px;display:flex;gap:12px;align-items:flex-start">
            <div style="color:var(--teal);font-size:16px">💡</div>
            <div style="font-size:12px;color:var(--slate);line-height:1.6">
              <strong>How it works:</strong> Choose a booking status above, then add as many timing rules as you need.
              Each rule defines when the email fires — immediately, N days before/after the appointment, or on a
              specific date. Multiple rules for the same status all run independently.
            </div>
          </div>
        </div>

        <div class="panel-footer">
          <button type="button" class="btn btn-outline-secondary btn-sm" onclick="gotoStep(2)">← Back to
            Content</button>
          <button type="submit" class="btn btn-primary btn-sm"
            style="padding-left:32px;padding-right:32px;font-weight:700">Save Template & Rules</button>
        </div>
      </div>

      <script>
        (function () {
          var cb = document.getElementById('attach-invoice-pdf-toggle');
          if (!cb) return;
          var label = cb.closest('label');
          var slider = label && label.querySelector('.invpdf-slider');
          var knob   = label && label.querySelector('.invpdf-knob');
          function paint() {
            if (!slider || !knob) return;
            slider.style.background = cb.checked ? 'var(--teal)' : '#cbd5e1';
            knob.style.left = cb.checked ? '22px' : '2px';
          }
          cb.addEventListener('change', paint);
          paint();
        })();
      </script>
    </div>
  </div>
</form>

<?php if ($templateId): ?>
  <form method="POST" id="send-form" style="display:none">
    <input type="hidden" name="action" value="send_now">
    <input type="hidden" name="send_now_to" id="send-to" value="">
  </form>
<?php endif; ?>

<template id="cond-template">
  <div class="cond-item">
    <div class="cond-meta">
      <span class="cond-meta-dot cond-meta-dot--unsaved"></span>
      <span>New rule — <strong>save the template</strong> to record the creation date. This rule will only apply to
        appointments created after that point.</span>
    </div>
    <div class="cond-field-group cond-course-type-group">
      <span class="cond-label">Course Type</span>
      <select name="cond_course_type[]">
        <option value="">Any Type</option>
        <?php foreach ($courseTypes as $t): ?>
          <option value="<?= $t ?>"><?= $t ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cond-field-group">
      <span class="cond-label">Trigger</span>
      <div class="cond-timing-wrap">
        <select name="cond_direction[]" style="width:100%" onchange="toggleTimingFields(this)">
          <option value="after">Days After the Course Date</option>
          <option value="before">Days Before the Course Date</option>
          <option value="today">On the Course Date</option>
          <option value="immediate">Immediately</option>
          <option value="on_date">On a Specific Date</option>
        </select>
      </div>
    </div>
    <div class="cond-field-group cond-days-group">
      <span class="cond-label cond-days-label">Days After Course</span>
      <input type="number" name="cond_days[]" value="1" min="0" max="365">
    </div>
    <div class="cond-field-group cond-date-group" style="display:none">
      <span class="cond-label">Specific Date</span>
      <input type="date" name="cond_specific_date[]" value="">
    </div>
    <div class="cond-field-group cond-time-group">
      <span class="cond-label">Time of Day</span>
      <input type="time" name="cond_time[]" value="09:00">
    </div>
    <div class="cond-field-group" style="flex:0 0 90px">
      <span class="cond-label">Rule</span>
      <input type="hidden" name="cond_is_active[]" value="1" class="is-active-val">
      <button type="button" class="is-active-btn" onclick="toggleIsActive(this)"
        style="height:36px;width:100%;border:1px solid #6ee7b7;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;background:#d1fae5;color:#065f46">
        Active
      </button>
    </div>
    <button type="button" class="cond-rm" onclick="removeCond(this)" title="Remove Rule">✕</button>
  </div>
</template>

<script>
  var editor, previewTimer;

  var formStatuses = <?= json_encode($leadStatuses) ?>;
  var orderLeadStatuses = <?= json_encode($orderLeadStatuses) ?>;
  var orderStatuses = <?= json_encode($orderStatuses) ?>;
  var apptStatuses = <?= json_encode($attendanceStatuses) ?>;
  var shippingStatuses = { pending: 'Pending', processing: 'Processing', shipped: 'Shipped', delivered: 'Delivered', returned: 'Returned' };
  var currentGlobalStatus = <?= json_encode($globalStatus) ?>;

  function updateStatusOptions(cat) {
    var sel = document.getElementById('global-status');
    if (!sel) return;

    var labelEl = document.getElementById('status-trigger-label');

    if (!cat) {
      sel.innerHTML = '<option value="">Select Source First</option>';
      var note = document.getElementById('status-note');
      if (note) note.textContent = 'Please select a source category first.';
      if (labelEl) labelEl.textContent = 'Booking Status Trigger';
      updateCondForCategory('');
      return;
    }

    var statuses;
    if (cat === 'forms') statuses = formStatuses;
    else if (cat === 'orders') statuses = orderLeadStatuses;
    else if (cat === 'shipping') statuses = shippingStatuses;
    else statuses = apptStatuses;

    if (labelEl) {
      if (cat === 'shipping') labelEl.textContent = 'Shipping Status Trigger';
      else if (cat === 'orders') labelEl.textContent = 'Lead Status Trigger';
      else labelEl.textContent = 'Booking Status Trigger';
    }

    var current = sel.value || currentGlobalStatus;
    sel.innerHTML = '<option value="">Select Trigger</option>';
    Object.keys(statuses).forEach(function (v) {
      var opt = document.createElement('option');
      opt.value = v;
      opt.textContent = statuses[v];
      if (v === current) opt.selected = true;
      sel.appendChild(opt);
    });
    var note = document.getElementById('status-note');
    if (note) {
      if (cat === 'forms') note.textContent = 'Lead statuses (Form Leads category)';
      else if (cat === 'orders') note.textContent = 'Lead statuses (Order Leads category)';
      else if (cat === 'shipping') note.textContent = 'Shipping statuses (Shipping category)';
      else note.textContent = 'Appointment/booking statuses';
    }
    updateCondForCategory(cat);
  }

  function updateCondForCategory(cat) {
    var isLeadCat = (cat === 'forms' || cat === 'orders');
    var isShippingCat = (cat === 'shipping');
    document.querySelectorAll('.cond-item').forEach(function (item) {
      // Show/hide Course Type
      var ctGroup = item.querySelector('.cond-course-type-group');
      if (ctGroup) ctGroup.style.display = (isLeadCat || isShippingCat) ? 'none' : '';

      // Update trigger dropdown options
      var dirSel = item.querySelector('select[name="cond_direction[]"]');
      if (!dirSel) return;
      var curVal = dirSel.value;

      if (isShippingCat) {
        var shippingOpts = [
          { value: 'after', label: 'Days After' },
          { value: 'before', label: 'Days Before' },
          { value: 'immediate', label: 'Immediately' },
          { value: 'on_date', label: 'On a Specific Date' },
        ];
        dirSel.innerHTML = '';
        shippingOpts.forEach(function (o) {
          var opt = document.createElement('option');
          opt.value = o.value; opt.textContent = o.label;
          if (o.value === curVal) opt.selected = true;
          dirSel.appendChild(opt);
        });
      } else if (isLeadCat) {
        var opts = [
          { value: 'after', label: 'Days After the Submission' },
          { value: 'immediate', label: 'Immediately' },
          { value: 'on_date', label: 'On a Specific Date' },
        ];
        // Preserve legacy 'before' selection
        if (curVal === 'before') opts.push({ value: 'before', label: 'Days Before Course' });
        dirSel.innerHTML = '';
        opts.forEach(function (o) {
          var opt = document.createElement('option');
          opt.value = o.value; opt.textContent = o.label;
          if (o.value === curVal) opt.selected = true;
          dirSel.appendChild(opt);
        });
      } else if (cat === 'schedule') {
        var fullOpts = [
          { value: 'after', label: 'Days After the Course Date' },
          { value: 'before', label: 'Days Before the Course Date' },
          { value: 'today', label: 'On the Course Date' },
          { value: 'immediate', label: 'Immediately' },
          { value: 'on_date', label: 'On a Specific Date' },
        ];
        dirSel.innerHTML = '';
        fullOpts.forEach(function (o) {
          var opt = document.createElement('option');
          opt.value = o.value; opt.textContent = o.label;
          if (o.value === curVal) opt.selected = true;
          dirSel.appendChild(opt);
        });
      }

      // Update days label
      var daysLabel = item.querySelector('.cond-days-label');
      if (daysLabel) {
        if (dirSel.value === 'before') daysLabel.textContent = 'Days Before Course';
        else daysLabel.textContent = isLeadCat ? 'Days After Submission' : 'Days After Course';
      }
    });
  }

  function gotoStep(n) {
    document.querySelectorAll('.panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.step-item').forEach(s => s.classList.remove('active'));
    document.getElementById('panel-' + n).classList.add('active');
    document.querySelectorAll('.step-item')[n - 1].classList.add('active');

    if (n === 2) {
      setTimeout(() => {
        if (editor) {
          editor.refresh();
          refreshPreview();
        }
      }, 100);
    }

    if (n === 3) {
      var cat = document.getElementById('category-dropdown').value || 'orders';
      updateStatusOptions(cat);
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    editor = CodeMirror.fromTextArea(document.getElementById('body_html'), {
      mode: 'htmlmixed',
      theme: 'dracula',
      lineNumbers: true,
      lineWrapping: true,
      tabSize: 2,
      viewportMargin: Infinity
    });

    editor.on('change', () => {
      document.getElementById('char-count').textContent = editor.getValue().length.toLocaleString() + ' characters';
      clearTimeout(previewTimer);
      previewTimer = setTimeout(refreshPreview, 400);
    });

    refreshPreview();

    document.getElementById('email-form').addEventListener('submit', () => editor.save());

    document.addEventListener('click', e => {
      if (!e.target.closest('.var-dropdown')) {
        var menu = document.getElementById('var-menu');
        if (menu) menu.classList.remove('open');
      }
    });

    // Apply category-specific UI to existing rules on initial load
    var initCat = document.getElementById('category-dropdown').value;
    if (initCat) updateCondForCategory(initCat);
  });

  function toggleSender() {
    var edit = document.getElementById('sender-edit');
    var btn = document.getElementById('edit-btn');
    edit.classList.toggle('open');
    btn.textContent = edit.classList.contains('open') ? 'Done' : 'Edit Details';
  }

  function updateSender() {
    var name = (document.getElementById('ui_from_name')?.value || '').trim() || <?= json_encode($emailCfg['sender_name'] ?? 'Excel Hearing') ?>;
    var email = (document.getElementById('ui_from_email')?.value || '').trim() || <?= json_encode($emailCfg['sender_email'] ?? 'info@excelhearing.co.uk') ?>;
    document.querySelector('.profile-name').textContent = name;
    document.querySelector('.profile-email').textContent = email;
    // Keep reply-to in sync when "same as sender" is checked
    var cb = document.getElementById('same-sender');
    if (cb && cb.checked) syncReply(true);
  }

  function syncReply(checked) {
    var rt = document.getElementById('ui_reply_to');
    var fe = document.getElementById('ui_from_email');
    rt.readOnly = checked;
    rt.style.background = checked ? '#f1f5f9' : '';
    rt.style.color = checked ? 'var(--muted)' : '';
    rt.style.cursor = checked ? 'not-allowed' : '';
    if (checked && fe) {
      rt.value = fe.value;
      document.getElementById('hidden_reply_to_email').value = fe.value;
    }
  }

  function setMode(m) {
    var ef = document.getElementById('ed-frame');
    var pf = document.getElementById('prev-frame');
    document.querySelectorAll('.ed-tab').forEach(t => t.classList.remove('active'));

    if (m === 'editor') {
      ef.classList.add('active');
      pf.classList.remove('active');
      document.querySelectorAll('.ed-tab')[0].classList.add('active');
      setTimeout(() => editor.refresh(), 50);
    } else {
      ef.classList.remove('active');
      pf.classList.add('active');
      document.querySelectorAll('.ed-tab')[1].classList.add('active');
      refreshPreview();
    }
  }

  function refreshPreview() {
    var f = document.getElementById('prev-if');
    if (f && editor) {
      var content = editor.getValue() || '<div style="color:#64748b;padding:40px;text-align:center;font-family:sans-serif">Enter HTML content in the editor to see a preview here.</div>';
      f.srcdoc = content;
    }
  }

  function setView(v) {
    var f = document.getElementById('prev-if');
    f.className = v === 'web' ? 'prev-if web' : 'prev-if mobile';
  }

  function toggleVars() {
    document.getElementById('var-menu').classList.toggle('open');
  }

  function insertVar(v) {
    if (editor) {
      editor.replaceRange(v, editor.getCursor());
      editor.focus();
    }
  }

  function updateFileCount(input) {
    var el = document.getElementById('new-files-count');
    if (input.files.length > 0) {
      el.textContent = 'Selected ' + input.files.length + ' new file(s) to upload.';
    } else {
      el.textContent = '';
    }
  }

  function insertSample() {
    if (!editor) return;
    if (editor.getValue().trim() && !confirm('This will replace your current content. Continue?')) return;
    var s = `<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #334155; line-height: 1.6; margin: 0; padding: 0; }
    .container { max-width: 600px; margin: 40px auto; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; background: #ffffff; }
    .header { background: #0d9488; padding: 30px; text-align: center; color: white; }
    .content { padding: 40px; }
    .footer { background: #f8fafc; padding: 20px; text-align: center; font-size: 12px; color: #94a3b8; }
    .btn { display: inline-block; padding: 12px 24px; background: #0d9488; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: bold; margin-top: 20px; }
  </style>
</head>
<body>
  <div class="container">
    <div class="header">
      <h1 style="margin:0">Course Confirmation</h1>
    </div>
    <div class="content">
      <p>Hello {{PreferredName}},</p>
      <p>Thank you for choosing Excel Hearing. This is to confirm your booking for <strong>{{CourseName}}</strong>.</p>
      
      <div style="background:#f1f5f9; padding:20px; border-radius:8px; margin:20px 0">
        <p style="margin:0"><strong>Date:</strong> {{CourseDate}}</p>
        <p style="margin:5px 0 0"><strong>Location:</strong> {{Location}}</p>
      </div>

      <p>We look forward to seeing you there.</p>
      
      <a href="#" class="btn">View Booking Details</a>
    </div>
    <div class="footer">
      &copy; Excel Hearing. All rights reserved.
    </div>
  </div>
</body>
</html>`;
    editor.setValue(s);
    refreshPreview();
  }

  function toggleTimingFields(select) {
    var item = select.closest('.cond-item');
    var daysGroup = item.querySelector('.cond-days-group');
    var dateGroup = item.querySelector('.cond-date-group');
    var timeGroup = item.querySelector('.cond-time-group');
    var daysLabel = item.querySelector('.cond-days-label');
    var val = select.value;
    var cat = document.getElementById('category-dropdown').value;
    var isLeadCat = (cat === 'forms' || cat === 'orders' || cat === 'shipping');

    if (val === 'immediate') {
      daysGroup.style.display = 'none';
      if (dateGroup) dateGroup.style.display = 'none';
      timeGroup.style.display = 'none';
    } else if (val === 'today') {
      daysGroup.style.display = 'none';
      if (dateGroup) dateGroup.style.display = 'none';
      timeGroup.style.display = 'flex';
    } else if (val === 'on_date') {
      daysGroup.style.display = 'none';
      if (dateGroup) dateGroup.style.display = 'flex';
      timeGroup.style.display = 'flex';
    } else {
      daysGroup.style.display = 'flex';
      if (dateGroup) dateGroup.style.display = 'none';
      timeGroup.style.display = 'flex';
      if (daysLabel) {
        if (val === 'before') daysLabel.textContent = 'Days Before Course';
        else daysLabel.textContent = isLeadCat ? 'Days After Submission' : 'Days After Course';
      }
    }
  }

  function toggleIsActive(btn) {
    var hidden = btn.previousElementSibling;
    var isActive = hidden.value === '1';
    hidden.value = isActive ? '0' : '1';
    btn.textContent = isActive ? 'Paused' : 'Active';
    btn.style.background = isActive ? '#fee2e2' : '#d1fae5';
    btn.style.color = isActive ? '#991b1b' : '#065f46';
    btn.style.borderColor = isActive ? '#fca5a5' : '#6ee7b7';
  }

  function addCond() {
    var nc = document.getElementById('no-cond');
    if (nc) nc.remove();
    var clone = document.getElementById('cond-template').content.cloneNode(true);
    document.getElementById('cond-list').appendChild(clone);
    var cat = document.getElementById('category-dropdown').value;
    if (cat) updateCondForCategory(cat);
  }

  function removeCond(btn) {
    btn.closest('.cond-item').remove();
    if (!document.querySelector('.cond-item')) {
      var d = document.createElement('div');
      d.id = 'no-cond';
      d.style.cssText = 'padding:50px;text-align:center;background:white;border:2px dashed var(--border);border-radius:16px;color:var(--muted)';
      d.innerHTML = '<div style="font-size:32px;margin-bottom:12px">⏳</div><p style="font-weight:600;margin:0">No timing rules yet.</p><p style="font-size:12px;margin:8px 0 0">Select a status above, then click "+ Add Rule" to define when emails send.</p>';
      document.getElementById('cond-list').appendChild(d);
    }
  }

  function updateActiveLabel(cb) {
    var state = document.getElementById('active-state');
    if (state) state.textContent = cb.checked ? 'Enabled' : 'Disabled';
    state.style.color = cb.checked ? 'var(--teal)' : 'var(--muted)';
  }

  function doSend() {
    var isSaved = <?= $templateId ? 'true' : 'false' ?>;

    if (!isSaved) {
      alert('Please create and save the template first before sending a test email.');
      return;
    }

    var v = document.getElementById('to_email').value.trim();
    if (!v) {
      var currentTo = "<?= clean($template['to_email'] ?? '') ?>";
      if (currentTo) v = currentTo;
      else {
        alert('Please specify a "Test Override Email" in Step 1 first.');
        gotoStep(1);
        return;
      }
    }

    if (!confirm('Send a test version of this template to ' + v + '?')) return;

    document.getElementById('send-to').value = v;
    document.getElementById('send-form').submit();
  }

  // ── Receiver Configuration helpers ──────────────────────────────────────────

  function toggleReceiverOther(val) {
    document.getElementById('receiver-other-wrap').style.display = val === 'other' ? '' : 'none';
  }

  function toggleCcBcc(key, enabled) {
    document.getElementById(key + '-wrap').style.display = enabled ? '' : 'none';
  }

  function getTagData(key) {
    var hidden = document.getElementById(key + '-hidden');
    try { return JSON.parse(hidden.value) || []; } catch (e) { return []; }
  }

  function setTagData(key, arr) {
    document.getElementById(key + '-hidden').value = JSON.stringify(arr);
  }

  function renderChips(key) {
    var tags = getTagData(key);
    var chips = document.getElementById(key + '-chips');
    chips.innerHTML = '';
    tags.forEach(function (email) {
      var span = document.createElement('span');
      span.className = 'tag-chip';
      span.textContent = email;
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'tag-remove';
      btn.textContent = '×';
      btn.onclick = function () { removeTag(this, key); };
      span.appendChild(btn);
      chips.appendChild(span);
    });
  }

  function commitTag(key) {
    var input = document.getElementById(key + '-input');
    var val = input.value.trim().replace(/,+$/, '').trim();
    if (!val) return;
    var tags = getTagData(key);
    if (!tags.includes(val)) { tags.push(val); setTagData(key, tags); }
    input.value = '';
    renderChips(key);
  }

  function handleTagKey(event, key) {
    if (event.key === 'Enter' || event.key === ',') {
      event.preventDefault();
      commitTag(key);
    } else if (event.key === 'Backspace' && event.target.value === '') {
      var tags = getTagData(key);
      if (tags.length) { tags.pop(); setTagData(key, tags); renderChips(key); }
    }
  }

  function removeTag(btn, key) {
    var email = btn.parentElement.textContent.replace('×', '').trim();
    var tags = getTagData(key).filter(function (t) { return t !== email; });
    setTagData(key, tags);
    renderChips(key);
  }
</script>

<?php renderFooter(); ?>
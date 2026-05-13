<?php
/**
 * LeadService.php
 * Handles all logic for managing leads.
 */

/**
 * Handles POST actions for leads (archive, unarchive, delete).
 * @return void
 */
function handleLeadActions(): void
{
    $_currentUser = currentUser();
    $db = getDB();

    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_currentUser['role'] ?? '') === 'admin'
        && (isset($_POST['archive_lead']) || isset($_POST['unarchive_lead']) || isset($_POST['delete_lead']))) {
        
        $leadId = (int)($_POST['lead_id'] ?? 0);
        if ($leadId) {
            // Check if archived column exists on appointments
            $apptHasArchived = false;
            try {
                $col = $db->query("SHOW COLUMNS FROM appointments LIKE 'archived'");
                $apptHasArchived = ($col && $col->rowCount() > 0);
            } catch (Exception $e) {}

            if (isset($_POST['delete_lead'])) {
                logActivity($leadId, null, 'Lead Deleted', 'Lead permanently deleted by ' . (currentUser()['full_name'] ?? 'staff'));
                try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$leadId]); } catch (Exception $e) {}
                $db->prepare("DELETE FROM appointments WHERE lead_id=?")->execute([$leadId]);
                $db->prepare("DELETE FROM leads WHERE id=?")->execute([$leadId]);
                setFlash('success', 'Lead and all related bookings deleted.');
            } else {
                $archived = isset($_POST['archive_lead']) ? 1 : 0;
                $db->prepare("UPDATE leads SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $leadId]);
                if ($apptHasArchived) {
                    $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE lead_id=?")->execute([$archived, $leadId]);
                }
                if ($archived) {
                    try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$leadId]); } catch (Exception $e) {}
                }
                logActivity(
                    $leadId,
                    null,
                    $archived ? 'Lead Archived' : 'Lead Unarchived',
                    ($archived ? 'Lead archived by ' : 'Lead unarchived by ') . (currentUser()['full_name'] ?? 'staff')
                );
                setFlash('success', $archived ? 'Lead and bookings archived.' : 'Lead and bookings unarchived.');
            }
        }
        header('Location: leads.php' . (!empty($_POST['archived_view']) ? '?archived=1' : ''));
        exit;
    }
}

/**
 * Fetches leads data based on filters.
 * @return array
 */
function getLeadsData(): array
{
    $db = getDB();
    $data = [];

    // Safely check if woo_order_status column exists
    $data['hasWooStatus'] = false;
    try {
        $col = $db->query("SHOW COLUMNS FROM appointments LIKE 'woo_order_status'");
        $data['hasWooStatus'] = ($col->rowCount() > 0);
    } catch (Exception $e) {}

    $data['search'] = trim($_GET['search'] ?? '');
    $data['status'] = $_GET['status'] ?? '';
    $data['woo_status'] = $_GET['woo_status'] ?? '';
    $data['dupeOnly'] = !empty($_GET['dupes']);
    $data['archivedView'] = !empty($_GET['archived']);
    $data['page'] = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 25;
    $offset = ($data['page'] - 1) * $perPage;

    // Sorting
    $allowed_sorts = [
        'order_id' => 'CAST(COALESCE(a.woo_order_id, l.submission_id) AS UNSIGNED)',
        'name' => 'l.first_name',
        'lead_type' => "CASE WHEN a.woo_order_id IS NOT NULL THEN 1 WHEN l.source LIKE 'Elementor Form:%' THEN 2 ELSE 3 END",
        'lead_date' => 'COALESCE(l.lead_date, l.created_at)',
        'lead_status' => 'l.status',
        'order_status' => 'COALESCE(a.woo_order_status, \'\')',
    ];
    $data['sort'] = isset($_GET['sort']) && array_key_exists($_GET['sort'], $allowed_sorts) ? $_GET['sort'] : 'order_id';
    $data['dir'] = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
    $orderSQL = $allowed_sorts[$data['sort']] . ' ' . $data['dir'];

    $where = [$data['archivedView'] ? 'l.archived = 1' : 'l.archived = 0', "NOT (l.source LIKE 'Elementor Form:%' AND l.status != 'enrolled')"];
    $params = [];

    if ($data['search']) {
        $where[] = "(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR l.postcode LIKE ? OR l.city LIKE ?)";
        $s = "%" . $data['search'] . "%";
        array_push($params, $s, $s, $s, $s, $s, $s);
    }
    if ($data['status']) {
        $where[] = "l.status = ?";
        $params[] = $data['status'];
    }
    if ($data['woo_status'] && $data['hasWooStatus']) {
        $where[] = "a.woo_order_status = ?";
        $params[] = $data['woo_status'];
    }
    if ($data['dupeOnly']) {
        $where[] = "(
            LOWER(l.email) IN (SELECT LOWER(email) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1)
            OR (l.phone IS NOT NULL AND TRIM(l.phone) != '' AND TRIM(l.phone) IN (SELECT TRIM(phone) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1))
            OR CONCAT(LOWER(TRIM(l.first_name)),' ',LOWER(TRIM(l.last_name))) IN (SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1)
        )";
    }

    $whereSQL = implode(' AND ', $where);

    $countSQL = "SELECT COUNT(*) FROM leads l LEFT JOIN appointments a ON a.id = (SELECT MAX(id) FROM appointments WHERE lead_id = l.id AND woo_order_id IS NOT NULL AND woo_order_id != '') WHERE $whereSQL";
    $countStmt = $db->prepare($countSQL);
    $countStmt->execute($params);
    $data['totalCount'] = (int) $countStmt->fetchColumn();
    $data['totalPages'] = max(1, ceil($data['totalCount'] / $perPage));

    $wooStatusSelect = $data['hasWooStatus'] ? "a.woo_order_status," : "NULL AS woo_order_status,";

    $stmt = $db->prepare("
        SELECT l.*, a.woo_order_id, $wooStatusSelect a.amount_paid, a.status AS appt_status,
               b.id AS booking_id, b.appointment_date AS booking_date
        FROM leads l
        LEFT JOIN appointments a ON a.id = (SELECT MAX(id) FROM appointments WHERE lead_id = l.id AND woo_order_id IS NOT NULL AND woo_order_id != '')
        LEFT JOIN appointments b ON b.id = (SELECT MAX(id) FROM appointments WHERE lead_id = l.id)
        WHERE $whereSQL
        ORDER BY $orderSQL
        LIMIT $perPage OFFSET $offset
    ");
    $stmt->execute($params);
    $data['leads'] = $stmt->fetchAll();

    // ── Duplicate detection ──────────────────────────────────────────────────
    $_odBase = "archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled')";
    $data['dupOrderEmails'] = $db->query("SELECT LOWER(email), COUNT(*) FROM leads WHERE $_odBase AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    $data['dupOrderPhones'] = $db->query("SELECT TRIM(phone), COUNT(*) FROM leads WHERE $_odBase AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    $data['dupOrderNames'] = $db->query("SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))), COUNT(*) FROM leads WHERE $_odBase GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    $data['dupeTotalCount'] = (int) $db->query("SELECT COUNT(*) FROM leads l WHERE l.archived=0 AND NOT (l.source LIKE 'Elementor Form:%' AND l.status != 'enrolled') AND (LOWER(l.email) IN (SELECT LOWER(email) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND email != '' GROUP BY LOWER(email) HAVING COUNT(*) > 1) OR (l.phone IS NOT NULL AND TRIM(l.phone) != '' AND TRIM(l.phone) IN (SELECT TRIM(phone) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') AND phone IS NOT NULL AND TRIM(phone) != '' GROUP BY TRIM(phone) HAVING COUNT(*) > 1)) OR CONCAT(LOWER(TRIM(l.first_name)),' ',LOWER(TRIM(l.last_name))) IN (SELECT CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) FROM leads WHERE archived=0 AND NOT (source LIKE 'Elementor Form:%' AND status != 'enrolled') GROUP BY CONCAT(LOWER(TRIM(first_name)),' ',LOWER(TRIM(last_name))) HAVING COUNT(*) > 1))")->fetchColumn();

    return $data;
}
/**
 * Fetches all details for a single lead, including appointments, activity log, and email/sms history.
 * @param int $id
 * @return array|null
 */
function getLeadDetails(int $id): ?array
{
    $db = getDB();
    $lead = $db->prepare("SELECT * FROM leads WHERE id = ?");
    $lead->execute([$id]);
    $lead = $lead->fetch();

    if (!$lead) return null;

    $data = ['lead' => $lead];

    // Appointments
    $apptSql = 'SELECT a.*, c.name AS course_name_db, c.location AS location_db, c.course_type AS course_type_default'
             . ' FROM appointments a'
             . ' LEFT JOIN courses c ON c.id = a.course_id'
             . ' WHERE a.lead_id = ? AND (a.archived IS NULL OR a.archived = 0)'
             . ' ORDER BY a.appointment_date DESC, a.created_at DESC';
    $apptStmt = $db->prepare($apptSql);
    $apptStmt->execute([$id]);
    $data['appointments'] = $apptStmt->fetchAll();

    // Activities
    $activities = $db->prepare("SELECT * FROM activity_log WHERE lead_id = ? ORDER BY created_at DESC LIMIT 30");
    $activities->execute([$id]);
    $data['activities'] = $activities->fetchAll();

    // Duplicate check
    $dupStmt = $db->prepare("SELECT COUNT(*) FROM leads WHERE LOWER(email) = LOWER(?) AND id != ? AND (archived IS NULL OR archived = 0)");
    $dupStmt->execute([$lead['email'], $id]);
    $data['isDuplicate'] = (int)$dupStmt->fetchColumn() > 0;

    // Email History
    $data['emailHistory'] = [];
    try {
        $hasLeadIdCol = (bool)$db->query("SHOW COLUMNS FROM `email_queue` LIKE 'lead_id'")->fetch();
        $ehBase = "SELECT eq.id, eq.subject, eq.status, eq.scheduled_at, eq.sent_at,
                          eq.body_html, eq.error_message, eq.created_at,
                          COALESCE(eq.last_error, eq.error_message) AS display_error,
                          COALESCE(eq.attempts, 0) AS attempts,
                          eq.next_attempt_at,
                          t.title AS template_title,
                          ec.attendance_status, ec.direction, ec.days_after, ec.send_once_per_lead
                   FROM   email_queue eq
                   JOIN   email_templates t  ON t.id  = eq.template_id
                   LEFT   JOIN email_conditions ec ON ec.id = eq.condition_id";
        if ($hasLeadIdCol) {
            $ehSql = $ehBase . " WHERE eq.lead_id = ? ORDER BY eq.created_at DESC LIMIT 50";
        } else {
            $ehSql = $ehBase . " JOIN appointments a ON a.id = eq.appointment_id WHERE a.lead_id = ? ORDER BY eq.created_at DESC LIMIT 50";
        }
        $ehStmt = $db->prepare($ehSql);
        $ehStmt->execute([$id]);
        $data['emailHistory'] = $ehStmt->fetchAll();
    } catch (Throwable $e) {}

    // SMS History
    $data['smsHistory'] = [];
    try {
        $slStmt = $db->prepare("
            SELECT q.id, q.event_key, q.status, q.rendered_message,
                   q.phone_number, q.scheduled_at, q.sent_at, q.error_message, q.attempts,
                   q.entity_id AS appointment_id,
                   COALESCE(t.name, '(deleted)') AS template_name
            FROM   sms_queue q
            LEFT   JOIN sms_templates t ON t.id = q.template_id
            WHERE  q.lead_id = ?
            ORDER  BY q.created_at DESC
            LIMIT  50
        ");
        $slStmt->execute([$id]);
        $data['smsHistory'] = $slStmt->fetchAll();
    } catch (Throwable $e) {}

    return $data;
}

/**
 * Handles all actions from the lead view page.
 * @param int $id
 * @return void
 */
function handleLeadViewActions(int $id): void
{
    $db = getDB();
    $_currentUser = currentUser();
    $back = $_GET['back'] ?? $_POST['back'] ?? '';

    // Main Lead Actions (Delete/Archive)
    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_currentUser['role'] ?? '') === 'admin'
        && (isset($_POST['archive_lead']) || isset($_POST['unarchive_lead']) || isset($_POST['delete_lead']))) {
        
        if (isset($_POST['delete_lead'])) {
            logActivity($id, null, 'Lead Deleted', 'Lead permanently deleted by ' . ($_currentUser['full_name'] ?? 'staff'));
            try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$id]); } catch (Exception $e) {}
            $db->prepare("DELETE FROM appointments WHERE lead_id=?")->execute([$id]);
            $db->prepare("DELETE FROM leads WHERE id=?")->execute([$id]);
            setFlash('success', 'Lead and all related bookings deleted.');
            header('Location: ' . ($back === 'form_leads' ? 'form_leads.php' : 'leads.php'));
            exit;
        }

        $archived = isset($_POST['archive_lead']) ? 1 : 0;
        $db->prepare("UPDATE leads SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $id]);
        try {
            $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE lead_id=?")->execute([$archived, $id]);
        } catch (Exception $e) {}
        if ($archived) {
            try { $db->prepare("DELETE FROM email_queue WHERE lead_id=? AND status='pending'")->execute([$id]); } catch (Exception $e) {}
        }
        logActivity(
            $id,
            null,
            $archived ? 'Lead Archived' : 'Lead Unarchived',
            ($archived ? 'Lead archived by ' : 'Lead unarchived by ') . ($_currentUser['full_name'] ?? 'staff')
        );
        setFlash('success', $archived ? 'Lead and bookings archived.' : 'Lead and bookings unarchived.');
        header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
        exit;
    }

    // Email notification action handler
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['email_lead_action'])) {
        require_once '../backend/includes/email_trigger.php';
        $action = $_POST['email_lead_action'];
        if ($action === 'cancel_pending') {
            $queueIds = json_decode($_POST['cancel_queue_ids'] ?? '[]', true) ?: [];
            cancelPendingEmails($db, $queueIds);
        }
        if ($action === 'confirm_send') {
            $sendLeadId = (int)($_POST['send_lead_id'] ?? 0);
            $sendStatus = trim($_POST['send_status'] ?? '');
            if ($sendLeadId && $sendStatus) {
                triggerEmailsOnLeadStatusChange($db, $sendLeadId, $sendStatus, true);
                setFlash('success', 'Email notification queued.');
            }
        }
        unset($_SESSION['email_lead_check_pending']);
        header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
        exit;
    }

    // SMS notification action handler
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sms_lead_action'])) {
        require_once '../backend/includes/sms_trigger.php';
        $action = $_POST['sms_lead_action'];
        if ($action === 'cancel_pending') {
            $queueIds = json_decode($_POST['cancel_queue_ids'] ?? '[]', true) ?: [];
            cancelPendingSms($db, $queueIds);
        }
        if ($action === 'confirm_send') {
            $sendLeadId = (int)($_POST['send_lead_id'] ?? 0);
            $sendStatus = trim($_POST['send_status'] ?? '');
            if ($sendLeadId && $sendStatus) {
                triggerSmsOnLeadStatusChange($db, $sendLeadId, $sendStatus, true);
                setFlash('success', 'SMS notification queued.');
            }
        }
        unset($_SESSION['sms_lead_check_pending']);
        header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
        exit;
    }

    // Quick status update
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_status'])) {
        $newStatus = $_POST['status'];
        $isFormLead = ($back === 'form_leads') || (!empty($lead['source']) && strpos($lead['source'], 'Elementor Form:') === 0);
        $leadStatusOptions = $isFormLead ? getLeadStatuses() : getOrderLeadStatuses();
        
        $allowedStatuses = array_keys($leadStatusOptions);
        if (in_array($newStatus, $allowedStatuses)) {
            $db->prepare("UPDATE leads SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
            logActivity($id, null, 'Status Changed', 'Status updated to: ' . ($leadStatusOptions[$newStatus] ?? $newStatus));

            require_once '../backend/includes/email_trigger.php';
            $emailCheck = checkEmailsForLeadStatusChange($db, $id, $newStatus);
            if (!empty($emailCheck['matching_rules']) || !empty($emailCheck['existing_pending'])) {
                $_SESSION['email_lead_check_pending'] = [
                    'lead_id'          => $id,
                    'status'           => $newStatus,
                    'matching_rules'   => $emailCheck['matching_rules'],
                    'existing_pending' => $emailCheck['existing_pending'],
                ];
            }

            require_once '../backend/includes/sms_trigger.php';
            $smsCheck = checkSmsForLeadStatusChange($db, $id, $newStatus);
            if (!empty($smsCheck['matching_rules']) || !empty($smsCheck['existing_pending'])) {
                $_SESSION['sms_lead_check_pending'] = [
                    'lead_id'          => $id,
                    'status'           => $newStatus,
                    'matching_rules'   => $smsCheck['matching_rules'],
                    'existing_pending' => $smsCheck['existing_pending'],
                ];
            }
            setFlash('success', 'Status updated.');
        }
        header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
        exit;
    }
}

/**
 * Handles adding a new lead.
 * @return array|null Array of errors or null on success
 */
function handleLeadAdd(): ?array
{
    $db = getDB();
    $errors = [];
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return null;

    $data = [
        'first_name'     => trim($_POST['first_name'] ?? ''),
        'last_name'      => trim($_POST['last_name'] ?? ''),
        'email'          => trim($_POST['email'] ?? ''),
        'phone'          => trim($_POST['phone'] ?? ''),
        'gender'         => trim($_POST['gender'] ?? ''),
        'address_line1'  => trim($_POST['address_line1'] ?? ''),
        'address_line2'  => trim($_POST['address_line2'] ?? ''),
        'city'           => trim($_POST['city'] ?? ''),
        'county'         => trim($_POST['county'] ?? ''),
        'postcode'       => trim($_POST['postcode'] ?? ''),
        'qualification'  => trim($_POST['qualification'] ?? ''),
        'experience'     => trim($_POST['experience'] ?? ''),
        'lead_date'      => trim($_POST['lead_date'] ?? date('Y-m-d')),
        'status'         => trim($_POST['status'] ?? 'new'),
        'device_type'    => trim($_POST['device_type'] ?? ''),
        'notes'          => trim($_POST['notes'] ?? ''),
        'preferred_name' => trim($_POST['preferred_name'] ?? ''),
    ];

    if (!$data['first_name']) $errors[] = 'First name is required.';
    if (!$data['last_name'])  $errors[] = 'Last name is required.';
    if (!$data['email'])      $errors[] = 'Email is required.';
    elseif (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email address.';

    if (!$errors) {
        // Generate submission ID
        $lastElId = $db->query("SELECT MAX(CAST(submission_id AS UNSIGNED)) FROM leads WHERE submission_id REGEXP '^[0-9]+$'")->fetchColumn();
        $crmCount = (int)$db->query("SELECT COUNT(*) FROM leads WHERE source = 'Elementor Form: CRM Form'")->fetchColumn();
        $crmSubmissionId = ($lastElId ?: '0') . '-' . ($crmCount + 1);

        $stmt = $db->prepare("
            INSERT INTO leads (first_name, last_name, email, phone, gender,
            address_line1, address_line2, city, county, postcode,
            qualification, experience, lead_date, status, source, device_type, notes, preferred_name,
            submission_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        $stmt->execute([
            $data['first_name'], $data['last_name'], $data['email'], $data['phone'], $data['gender'],
            $data['address_line1'], $data['address_line2'], $data['city'], $data['county'], $data['postcode'],
            $data['qualification'], $data['experience'],
            $data['lead_date'] ?: date('Y-m-d'),
            $data['status'], 'Elementor Form: CRM Form', $data['device_type'], $data['notes'], $data['preferred_name'],
            $crmSubmissionId,
        ]);
        $newId = $db->lastInsertId();
        logActivity($newId, null, 'Lead Created', 'New lead added by ' . (currentUser()['full_name'] ?? 'staff'));
        setFlash('success', 'Lead created successfully!');
        header('Location: lead_view.php?id=' . $newId);
        exit;
    }
    return $errors;
}

/**
 * Handles editing an existing lead.
 * @param int $id
 * @param array $oldLead
 * @return array|null
 */
function handleLeadEdit(int $id, array $oldLead): ?array
{
    $db = getDB();
    $errors = [];
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return null;

    $fields = ['first_name','last_name','email','phone','gender','address_line1','address_line2',
               'city','county','postcode','country','qualification','experience','status','source',
               'device_type','notes','preferred_name',
               'shipping_address_line1','shipping_address_line2','shipping_city','shipping_county',
               'shipping_postcode','shipping_country','shipping_phone'];
    
    $data = [];
    foreach ($fields as $f) {
        $data[$f] = trim($_POST[$f] ?? '');
    }

    if (!$data['first_name']) $errors[] = 'First name is required.';
    if (!$data['last_name'])  $errors[] = 'Last name is required.';
    if (!$data['email'])      $errors[] = 'Email is required.';
    elseif (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email address.';

    if (!$errors) {
        $stmt = $db->prepare("
            UPDATE leads SET first_name=?, last_name=?, email=?, phone=?, gender=?,
            address_line1=?, address_line2=?, city=?, county=?, postcode=?, country=?,
            qualification=?, experience=?, status=?, source=?, device_type=?, notes=?, preferred_name=?,
            shipping_address_line1=?, shipping_address_line2=?, shipping_city=?, shipping_county=?,
            shipping_postcode=?, shipping_country=?, shipping_phone=?, updated_at=NOW()
            WHERE id=?
        ");
        $stmt->execute([
            $data['first_name'], $data['last_name'], $data['email'], $data['phone'], $data['gender'],
            $data['address_line1'], $data['address_line2'], $data['city'], $data['county'],
            $data['postcode'], $data['country'], $data['qualification'], $data['experience'],
            $data['status'], $data['source'], $data['device_type'], $data['notes'], $data['preferred_name'],
            $data['shipping_address_line1'], $data['shipping_address_line2'], $data['shipping_city'],
            $data['shipping_county'], $data['shipping_postcode'], $data['shipping_country'], $data['shipping_phone'],
            $id
        ]);
        logActivity($id, null, 'Lead Updated', 'Lead details updated by ' . (currentUser()['full_name'] ?? 'staff'));
        
        if ($data['status'] !== $oldLead['status']) {
            require_once '../backend/includes/email_trigger.php';
            $emailCheck = checkEmailsForLeadStatusChange($db, $id, $data['status']);
            if (!empty($emailCheck['matching_rules']) || !empty($emailCheck['existing_pending'])) {
                $_SESSION['email_lead_check_pending'] = [
                    'lead_id'          => $id,
                    'status'           => $data['status'],
                    'matching_rules'   => $emailCheck['matching_rules'],
                    'existing_pending' => $emailCheck['existing_pending'],
                ];
            }
            require_once '../backend/includes/sms_trigger.php';
            $smsCheck = checkSmsForLeadStatusChange($db, $id, $data['status']);
            if (!empty($smsCheck['matching_rules']) || !empty($smsCheck['existing_pending'])) {
                $_SESSION['sms_lead_check_pending'] = [
                    'lead_id'          => $id,
                    'status'           => $data['status'],
                    'matching_rules'   => $smsCheck['matching_rules'],
                    'existing_pending' => $smsCheck['existing_pending'],
                ];
            }
        }
        
        $back = $_POST['back'] ?? '';
        setFlash('success', 'Lead updated successfully!');
        header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
        exit;
    }
    return $errors;
}

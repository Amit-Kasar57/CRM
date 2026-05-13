<?php
/**
 * Condition-based SMS trigger service.
 * Mirrors includes/email_trigger.php but for SMS, using sms_conditions table.
 * This replaces the event-key / sms_trigger_rules approach with the same
 * template + conditions model that email automation uses.
 */

class SmsConditionService
{
    private PDO $db;
    private static bool $migrated = false;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->ensureTables();
    }

    // ── Schema setup ──────────────────────────────────────────────────────────────

    // ── Settings table ────────────────────────────────────────────────────────────

    private function ensureSettingsTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS `crm_settings` (
            `setting_key`   VARCHAR(100) NOT NULL PRIMARY KEY,
            `setting_value` TEXT         NOT NULL DEFAULT '',
            `updated_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function getDefaultCountryCode(): string
    {
        static $code = null;
        if ($code !== null) return $code;
        try {
            $this->ensureSettingsTable();
            $row = $this->db->query(
                "SELECT setting_value FROM crm_settings WHERE setting_key = 'sms_default_country_code' LIMIT 1"
            )->fetch();
            $val  = $row ? trim($row['setting_value']) : '';
            $code = $val !== '' ? $val : '+44';
        } catch (Throwable $e) {
            $code = '+44';
        }
        return $code;
    }

    // ── Schema setup ──────────────────────────────────────────────────────────────

    private function ensureTables(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS `sms_conditions` (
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
            CONSTRAINT `fk_sms_cond_tmpl` FOREIGN KEY (`template_id`)
                REFERENCES `sms_templates`(`id`) ON DELETE CASCADE,
            INDEX `idx_sms_cond_tmpl` (`template_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->migrateSmsQueue();
    }

    private function migrateSmsQueue(): void
    {
        if (self::$migrated) return;
        self::$migrated = true;

        $newCols = [
            'condition_id'           => "INT DEFAULT NULL",
            'appointment_id'         => "INT DEFAULT NULL",
            'triggered_status'       => "VARCHAR(50) DEFAULT NULL",
            'rule_name'              => "VARCHAR(255) DEFAULT NULL",
            'template_name_snapshot' => "VARCHAR(255) DEFAULT NULL",
            'trigger_source'         => "VARCHAR(30) DEFAULT NULL",
            'course_date'            => "DATE DEFAULT NULL",
        ];
        foreach ($newCols as $col => $def) {
            if (!$this->db->query("SHOW COLUMNS FROM `sms_queue` LIKE '{$col}'")->fetch()) {
                try { $this->db->exec("ALTER TABLE `sms_queue` ADD COLUMN `{$col}` {$def}"); } catch (Throwable $e) {}
            }
        }

        // appointments: appointment_time (synced from WooCommerce order attributes)
        if (!$this->db->query("SHOW COLUMNS FROM `appointments` LIKE 'appointment_time'")->fetch()) {
            try { $this->db->exec("ALTER TABLE `appointments` ADD COLUMN `appointment_time` TIME DEFAULT NULL"); } catch (Throwable $e) {}
        }

        // Back-fill appointment_id from entity_id for existing appointment-type rows
        try {
            $this->db->exec("
                UPDATE sms_queue
                SET appointment_id = entity_id
                WHERE entity_type = 'appointment'
                  AND appointment_id IS NULL
                  AND entity_id IS NOT NULL
            ");
        } catch (Throwable $e) {}
    }

    // ── Rule name ─────────────────────────────────────────────────────────────────

    public static function ruleName(string $templateName, array $cond): string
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

        return ($templateName ? $templateName . ' — ' : '') . $when . $statusPart;
    }

    // ── Condition CRUD ────────────────────────────────────────────────────────────

    public function getConditions(int $templateId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM sms_conditions WHERE template_id=? ORDER BY id");
        $stmt->execute([$templateId]);
        return $stmt->fetchAll();
    }

    /**
     * Sync conditions for a template without destroying queue history.
     * Uses the same signature-based diff as email_template_edit.php.
     */
    public function syncConditions(int $templateId, array $rows): void
    {
        $sig = function (?string $st, ?string $ct, int $d, string $tm, string $dir, int $opl, int $ia, ?string $sd): string {
            return ($st ?? '') . '|' . ($ct ?? '') . '|' . $d . '|' . $tm . '|' . $dir . '|' . $opl . '|' . $ia . '|' . ($sd ?? '');
        };

        $existingStmt = $this->db->prepare("SELECT * FROM sms_conditions WHERE template_id=?");
        $existingStmt->execute([$templateId]);
        $existingBySig = [];
        foreach ($existingStmt->fetchAll() as $exC) {
            $s = $sig(
                $exC['attendance_status'],
                $exC['course_type'],
                (int)$exC['days_after'],
                $exC['send_time'],
                $exC['direction'] ?? 'after',
                (int)($exC['send_once_per_lead'] ?? 0),
                (int)($exC['is_active'] ?? 1),
                $exC['specific_date'] ?? null
            );
            if (!isset($existingBySig[$s])) $existingBySig[$s] = $exC;
        }
        $keepIds = [];

        foreach ($rows as $row) {
            $dir  = in_array($row['direction'] ?? '', ['after','before','today','immediate','on_date'])
                ? $row['direction'] : 'after';
            $days = in_array($dir, ['immediate','today','on_date']) ? 0 : max(0, (int)($row['days_after'] ?? 0));
            $time = ($dir === 'immediate') ? '00:00:00'
                : (preg_match('/^\d{2}:\d{2}$/', $row['send_time'] ?? '') ? $row['send_time'] . ':00' : '09:00:00');
            $opl  = (($row['send_once_per_lead'] ?? '0') === '1') ? 1 : 0;
            $ia   = (($row['is_active'] ?? '1') === '1') ? 1 : 0;
            $st   = trim($row['attendance_status'] ?? '') ?: null;
            $ct   = trim($row['course_type'] ?? '') ?: null;
            $sd   = ($dir === 'on_date' && !empty($row['specific_date'])) ? trim($row['specific_date']) : null;

            $s = $sig($st, $ct, $days, $time, $dir, $opl, $ia, $sd);

            if (isset($existingBySig[$s])) {
                $keepIds[(int)$existingBySig[$s]['id']] = true;
                unset($existingBySig[$s]);
            } else {
                $this->db->prepare("
                    INSERT INTO sms_conditions
                        (template_id, attendance_status, course_type, days_after, send_time,
                         direction, send_once_per_lead, is_active, specific_date)
                    VALUES (?,?,?,?,?,?,?,?,?)
                ")->execute([$templateId, $st, $ct, $days, $time, $dir, $opl, $ia, $sd]);
                $keepIds[(int)$this->db->lastInsertId()] = true;
            }
        }

        if (!empty($existingBySig)) {
            $delIds = array_values(array_map(fn($r) => (int)$r['id'], $existingBySig));
            $ph     = implode(',', array_fill(0, count($delIds), '?'));
            $this->db->prepare("DELETE FROM sms_conditions WHERE template_id=? AND id IN ({$ph})")
                ->execute(array_merge([$templateId], $delIds));
        }
    }

    // ── Back-queue matching appointments (on template save) ───────────────────────

    public function backQueueForCondition(int $templateId, array $cond, string $bodyText, string $senderName): int
    {
        if (isset($cond['is_active']) && (int)$cond['is_active'] === 0) return 0;

        // Determine template category so we can route forms vs appointment-based templates
        $categoryRow = $this->db->prepare("SELECT category FROM sms_templates WHERE id = ? LIMIT 1");
        $categoryRow->execute([$templateId]);
        $templateCategory = ($categoryRow->fetchColumn() ?: 'orders');

        if ($templateCategory === 'forms' || $templateCategory === 'orders') {
            return $this->backQueueForFormCondition($templateId, $cond, $bodyText, $senderName);
        }

        $direction = $cond['direction'] ?? 'after';
        $curDate   = date('Y-m-d');

        // Date filter
        $dateCalc   = '1=1';
        $dateParams = [];
        if ($direction === 'before') {
            $dateCalc = "a.appointment_date > '{$curDate}'";
        } elseif ($direction === 'today') {
            $dateCalc = "a.appointment_date = '{$curDate}'";
        } elseif ($direction !== 'immediate' && $direction !== 'on_date') {
            $dateCalc   = "a.appointment_date <= DATE_SUB('{$curDate}', INTERVAL ? DAY)";
            $dateParams = [(int)$cond['days_after']];
        }

        // Dedup: don't re-queue if already pending or sent
        $notExists = "NOT EXISTS (
            SELECT 1 FROM sms_queue sq
            WHERE sq.appointment_id = a.id
              AND sq.condition_id   = ?
              AND sq.status IN ('pending','sent')
        )";
        $neParams = [(int)$cond['id']];

        $sql = "SELECT a.id, a.appointment_date, a.course_type AS appt_course_type, a.status,
                       a.training_location, a.training_address, a.amount_paid, a.payment_method,
                       a.woo_product_name, a.lead_id, a.appointment_time,
                       l.first_name, l.last_name, l.phone, l.preferred_name,
                       co.name AS course_name
                FROM   appointments a
                JOIN   leads l ON l.id = a.lead_id
                LEFT   JOIN courses co ON co.id = a.course_id
                WHERE  l.phone IS NOT NULL AND l.phone <> ''
                  AND  {$dateCalc}
                  AND  {$notExists}";
        $params = array_merge($dateParams, $neParams);

        if (!empty($cond['created_at'])) {
            $sql      .= " AND a.created_at >= ?";
            $params[]  = $cond['created_at'];
        }
        if (!empty($cond['attendance_status'])) {
            $sql      .= " AND a.status = ?";
            $params[]  = $cond['attendance_status'];
        }
        if (!empty($cond['course_type'])) {
            $sql      .= " AND a.course_type = ?";
            $params[]  = $cond['course_type'];
        }

        require_once __DIR__ . '/helpers.php';

        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $matched = $stmt->fetchAll();
        } catch (Throwable $e) {
            error_log('SmsConditionService::backQueue query: ' . $e->getMessage());
            return 0;
        }

        $queued   = 0;
        $days     = (int)($cond['days_after'] ?? 0);
        $sendTime = $cond['send_time'] ?: '09:00:00';

        foreach ($matched as $appt) {
            $phone = formatPhoneE164($appt['phone'], $this->getDefaultCountryCode());
            if (empty($phone)) continue;

            // Load dynamic product-attribute variables for this appointment
            $extraVars = [];
            try {
                $attrStmt = $this->db->prepare(
                    "SELECT attr_key, attr_value FROM appointment_attributes WHERE appointment_id = ?"
                );
                $attrStmt->execute([(int)$appt['id']]);
                foreach ($attrStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                    $extraVars[woo_attr_key_to_var_tag($ar['attr_key'])] = $ar['attr_value'];
                }
            } catch (Throwable $e) {}

            $appt['course_type'] = $appt['appt_course_type'];
            $rendered  = smsReplaceVars($bodyText, $appt, $extraVars);
            $apptDate  = $appt['appointment_date'];

            if ($direction === 'immediate') {
                $schedAt = date('Y-m-d H:i:s');
            } elseif ($direction === 'on_date' && !empty($cond['specific_date'])) {
                $schedAt = $cond['specific_date'] . ' ' . $sendTime;
            } elseif ($direction === 'before') {
                $schedAt = date('Y-m-d', strtotime($apptDate . ' -' . $days . ' days')) . ' ' . $sendTime;
            } elseif ($direction === 'after') {
                $schedAt = date('Y-m-d', strtotime($apptDate . ' +' . $days . ' days')) . ' ' . $sendTime;
            } elseif ($direction === 'today') {
                $schedAt = $apptDate . ' ' . $sendTime;
            } else {
                $schedAt = date('Y-m-d H:i:s');
            }

            try {
                $this->db->prepare("
                    INSERT INTO sms_queue
                        (template_id, condition_id, appointment_id, lead_id,
                         entity_type, entity_id,
                         recipient_name, phone_number, rendered_message, sender_name,
                         triggered_status, trigger_source, course_date, scheduled_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ")->execute([
                    $templateId,
                    (int)$cond['id'],
                    (int)$appt['id'],
                    (int)$appt['lead_id'],
                    'appointment',
                    (int)$appt['id'],
                    trim($appt['first_name'] . ' ' . $appt['last_name']),
                    $phone,
                    $rendered,
                    $senderName,
                    $appt['status'],
                    'cron',
                    $apptDate ?: null,
                    $schedAt,
                ]);
                $queued++;
            } catch (Throwable $e) {
                error_log('SmsConditionService::backQueue insert: ' . $e->getMessage());
            }
        }
        return $queued;
    }

    // ── Back-queue for forms category (lead-based, no appointment) ───────────────

    private function backQueueForFormCondition(int $templateId, array $cond, string $bodyText, string $senderName): int
    {
        if (isset($cond['is_active']) && (int)$cond['is_active'] === 0) return 0;

        $direction = $cond['direction'] ?? 'immediate';

        // Dedup: don't re-queue if already pending or sent for this lead + condition
        $notExists = "NOT EXISTS (
            SELECT 1 FROM sms_queue sq
            WHERE sq.lead_id     = l.id
              AND sq.condition_id = ?
              AND sq.status IN ('pending','sent')
              AND sq.appointment_id IS NULL
        )";
        $neParams = [(int)$cond['id']];

        $sql = "SELECT l.id, l.first_name, l.last_name, l.phone, l.email,
                       l.preferred_name, l.qualification, l.created_at,
                       COALESCE(l.status, '') AS status
                FROM   leads l
                WHERE  l.phone IS NOT NULL AND l.phone <> ''
                  AND  {$notExists}";
        $params = $neParams;

        if (!empty($cond['attendance_status'])) {
            $sql      .= " AND l.status = ?";
            $params[]  = $cond['attendance_status'];
        }
        if (!empty($cond['created_at'])) {
            $sql      .= " AND l.created_at >= ?";
            $params[]  = $cond['created_at'];
        }

        require_once __DIR__ . '/helpers.php';

        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $matched = $stmt->fetchAll();
        } catch (Throwable $e) {
            error_log('SmsConditionService::backQueueForFormCondition query: ' . $e->getMessage());
            return 0;
        }

        $queued   = 0;
        $days     = (int)($cond['days_after'] ?? 0);
        $sendTime = $cond['send_time'] ?: '09:00:00';

        foreach ($matched as $lead) {
            $phone = formatPhoneE164($lead['phone'], $this->getDefaultCountryCode());
            if (empty($phone)) continue;

            $anchorDate = !empty($lead['created_at'])
                ? date('Y-m-d', strtotime($lead['created_at']))
                : date('Y-m-d');

            if ($direction === 'immediate') {
                $schedAt = date('Y-m-d H:i:s');
            } elseif ($direction === 'on_date' && !empty($cond['specific_date'])) {
                $schedAt = $cond['specific_date'] . ' ' . $sendTime;
            } elseif ($direction === 'after') {
                $schedAt = date('Y-m-d', strtotime($anchorDate . ' +' . $days . ' days')) . ' ' . $sendTime;
            } elseif ($direction === 'today') {
                $schedAt = $anchorDate . ' ' . $sendTime;
            } else {
                $schedAt = $anchorDate . ' ' . $sendTime;
            }

            $dataRow = [
                'first_name'        => $lead['first_name'] ?? '',
                'last_name'         => $lead['last_name']  ?? '',
                'email'             => $lead['email']       ?? '',
                'phone'             => $lead['phone']       ?? '',
                'preferred_name'    => $lead['preferred_name'] ?? '',
                'qualification'     => $lead['qualification']  ?? '',
                'course_type'       => '',
                'appointment_date'  => '',
                'appointment_time'  => '',
                'training_location' => '',
                'training_address'  => '',
                'amount_paid'       => 0,
                'payment_method'    => '',
                'woo_product_name'  => '',
                'course_name'       => '',
                'status'            => $lead['status'],
            ];

            $rendered      = smsReplaceVars($bodyText, $dataRow);
            $recipientName = trim(($lead['first_name'] ?? '') . ' ' . ($lead['last_name'] ?? ''));

            try {
                $this->db->prepare("
                    INSERT INTO sms_queue
                        (template_id, condition_id, appointment_id, lead_id,
                         entity_type, entity_id,
                         recipient_name, phone_number, rendered_message, sender_name,
                         triggered_status, trigger_source, scheduled_at)
                    VALUES (?, ?, NULL, ?, 'lead', ?, ?, ?, ?, ?, ?, 'cron', ?)
                ")->execute([
                    $templateId,
                    (int)$cond['id'],
                    (int)$lead['id'],
                    (int)$lead['id'],
                    $recipientName ?: null,
                    $phone,
                    $rendered,
                    $senderName,
                    $lead['status'],
                    $schedAt,
                ]);
                $queued++;
            } catch (Throwable $e) {
                error_log('SmsConditionService::backQueueForFormCondition insert: ' . $e->getMessage());
            }
        }
        return $queued;
    }

    // ── Dry-run check (used before status change confirmation) ────────────────────

    /**
     * Returns matching conditions and any existing pending SMS for this appointment.
     * Does NOT queue anything — used to show the confirmation dialog.
     *
     * @return array{
     *   matching_rules: list<array{template_id:int,condition_id:int,template_name:string,rule_name:string}>,
     *   existing_pending: list<array{id:int,rule_name:string,template_name:string,triggered_status:string,scheduled_at:string}>
     * }
     */
    public function checkForStatusChange(int $apptId, string $newStatus): array
    {
        $out = ['matching_rules' => [], 'existing_pending' => []];
        try {
            // Existing pending SMS for this appointment
            $pStmt = $this->db->prepare("
                SELECT q.id,
                       COALESCE(q.rule_name, '') AS rule_name,
                       COALESCE(q.template_name_snapshot, t.name, '(unknown)') AS template_name,
                       COALESCE(q.triggered_status, '') AS triggered_status,
                       q.scheduled_at
                FROM   sms_queue q
                LEFT   JOIN sms_templates t ON t.id = q.template_id
                WHERE  q.appointment_id = ? AND q.status = 'pending'
                ORDER  BY q.created_at DESC
            ");
            $pStmt->execute([$apptId]);
            $out['existing_pending'] = $pStmt->fetchAll(PDO::FETCH_ASSOC);

            // Active conditions matching this status (schedule only — orders is now handled by checkForLeadStatusChange)
            $cStmt = $this->db->prepare("
                SELECT t.id AS template_id, t.name AS template_name,
                       c.id AS condition_id, c.attendance_status, c.course_type,
                       c.days_after, c.send_time, c.specific_date,
                       COALESCE(c.direction, 'after')    AS direction,
                       COALESCE(c.send_once_per_lead, 0) AS send_once_per_lead
                FROM   sms_templates t
                JOIN   sms_conditions c ON c.template_id = t.id
                WHERE  t.is_active = 1
                  AND  COALESCE(c.is_active, 1) = 1
                  AND  COALESCE(t.category, 'orders') = 'schedule'
                  AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
            ");
            $cStmt->execute([$newStatus]);
            $conditions = $cStmt->fetchAll();
            if (!$conditions) return $out;

            // Appointment must have a phone
            $aStmt = $this->db->prepare("
                SELECT a.id, a.course_type AS appt_course_type, a.lead_id
                FROM   appointments a
                JOIN   leads l ON l.id = a.lead_id
                WHERE  a.id = ? AND l.phone IS NOT NULL AND l.phone <> ''
            ");
            $aStmt->execute([$apptId]);
            $apptRow = $aStmt->fetch();
            if (!$apptRow) return $out;

            foreach ($conditions as $cond) {
                if (!empty($cond['course_type']) && $cond['course_type'] !== $apptRow['appt_course_type'])
                    continue;
                $out['matching_rules'][] = [
                    'template_id'   => (int)$cond['template_id'],
                    'condition_id'  => (int)$cond['condition_id'],
                    'template_name' => $cond['template_name'],
                    'rule_name'     => self::ruleName($cond['template_name'], $cond),
                ];
            }
        } catch (Throwable $e) {
            error_log('SmsConditionService::checkForStatusChange: ' . $e->getMessage());
        }
        return $out;
    }

    // ── Check lead SMS rules without queuing ──────────────────────────────────────

    public function checkForLeadStatusChange(int $leadId, string $newStatus): array
    {
        $out = ['matching_rules' => [], 'existing_pending' => []];
        try {
            $pStmt = $this->db->prepare("
                SELECT q.id,
                       COALESCE(q.rule_name, '') AS rule_name,
                       COALESCE(q.template_name_snapshot, t.name, '(unknown)') AS template_name,
                       COALESCE(q.triggered_status, '') AS triggered_status,
                       q.scheduled_at
                FROM   sms_queue q
                LEFT   JOIN sms_templates t ON t.id = q.template_id
                WHERE  q.lead_id = ? AND q.appointment_id IS NULL AND q.status = 'pending'
                ORDER  BY q.created_at DESC
            ");
            $pStmt->execute([$leadId]);
            $out['existing_pending'] = $pStmt->fetchAll(PDO::FETCH_ASSOC);

            $cStmt = $this->db->prepare("
                SELECT t.id AS template_id, t.name AS template_name,
                       c.id AS condition_id, c.attendance_status,
                       c.days_after, c.send_time,
                       COALESCE(c.direction, 'immediate') AS direction
                FROM   sms_templates t
                JOIN   sms_conditions c ON c.template_id = t.id
                WHERE  t.is_active = 1
                  AND  COALESCE(c.is_active, 1) = 1
                  AND  COALESCE(t.category, 'orders') IN ('forms', 'orders')
                  AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
            ");
            $cStmt->execute([$newStatus]);
            $conditions = $cStmt->fetchAll();
            if (!$conditions) return $out;

            $lStmt = $this->db->prepare("SELECT id FROM leads WHERE id = ? AND phone IS NOT NULL AND phone <> ''");
            $lStmt->execute([$leadId]);
            if (!$lStmt->fetch()) return $out;

            foreach ($conditions as $cond) {
                $out['matching_rules'][] = [
                    'template_id'   => (int)$cond['template_id'],
                    'condition_id'  => (int)$cond['condition_id'],
                    'template_name' => $cond['template_name'],
                    'rule_name'     => self::ruleName($cond['template_name'], $cond),
                ];
            }
        } catch (Throwable $e) {
            error_log('SmsConditionService::checkForLeadStatusChange: ' . $e->getMessage());
        }
        return $out;
    }

    // ── Trigger on status change (queues SMS for matching conditions) ──────────────

    /**
     * @return array{queued:int, skipped_dupes:list<array>}
     */
    public function triggerOnStatusChange(int $apptId, string $newStatus, bool $forceResend = false): array
    {
        $out = ['queued' => 0, 'skipped_dupes' => []];
        try {
            // Only fire schedule templates — orders templates are now handled by triggerOnLeadStatusChange
            $cStmt = $this->db->prepare("
                SELECT t.id AS template_id, t.name AS template_name,
                       t.body_text, t.sender_name,
                       c.id AS condition_id, c.attendance_status, c.course_type,
                       c.days_after, c.send_time, c.specific_date,
                       COALESCE(c.direction, 'after')        AS direction,
                       COALESCE(c.send_once_per_lead, 0)     AS send_once_per_lead,
                       COALESCE(c.is_active, 1)              AS is_active
                FROM   sms_templates t
                JOIN   sms_conditions c ON c.template_id = t.id
                WHERE  t.is_active = 1
                  AND  COALESCE(c.is_active, 1) = 1
                  AND  COALESCE(t.category, 'orders') = 'schedule'
                  AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
            ");
            $cStmt->execute([$newStatus]);
            $conditions = $cStmt->fetchAll();
            if (!$conditions) return $out;

            // Full appointment + lead row
            $aStmt = $this->db->prepare("
                SELECT a.id, a.appointment_date, a.course_type AS appt_course_type,
                       a.status, a.training_location, a.training_address, a.amount_paid, a.payment_method,
                       a.woo_product_name, a.lead_id, a.appointment_time,
                       l.first_name, l.last_name, l.phone, l.preferred_name,
                       co.name AS course_name
                FROM   appointments a
                JOIN   leads l  ON l.id = a.lead_id
                LEFT   JOIN courses co ON co.id = a.course_id
                WHERE  a.id = ? AND l.phone IS NOT NULL AND l.phone <> ''
            ");
            $aStmt->execute([$apptId]);
            $appt = $aStmt->fetch();
            if (!$appt) return $out;

            require_once __DIR__ . '/helpers.php';
            $phone = formatPhoneE164($appt['phone'], $this->getDefaultCountryCode());
            if (empty($phone)) return $out;

            // Load dynamic product-attribute variables for this appointment
            $extraVars = [];
            try {
                $attrStmt = $this->db->prepare(
                    "SELECT attr_key, attr_value FROM appointment_attributes WHERE appointment_id = ?"
                );
                $attrStmt->execute([$apptId]);
                foreach ($attrStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                    $extraVars[woo_attr_key_to_var_tag($ar['attr_key'])] = $ar['attr_value'];
                }
            } catch (Throwable $e) {}

            foreach ($conditions as $cond) {
                if (!empty($cond['course_type']) && $cond['course_type'] !== $appt['appt_course_type'])
                    continue;

                $ruleName = self::ruleName($cond['template_name'], $cond);

                // Dedup: one entry per (appointment + condition + triggered_status)
                $dupStmt = $this->db->prepare("
                    SELECT 1 FROM sms_queue
                    WHERE appointment_id = ? AND condition_id = ? AND triggered_status = ?
                    LIMIT 1
                ");
                $dupStmt->execute([$apptId, (int)$cond['condition_id'], $newStatus]);
                if ($dupStmt->fetchColumn() && !$forceResend) {
                    $out['skipped_dupes'][] = [
                        'template_id'   => (int)$cond['template_id'],
                        'condition_id'  => (int)$cond['condition_id'],
                        'template_name' => $cond['template_name'],
                        'rule_name'     => $ruleName,
                    ];
                    continue;
                }

                $direction = $cond['direction'] ?? 'after';
                $apptDate  = $appt['appointment_date'];
                $days      = (int)($cond['days_after'] ?? 0);
                $sendTime  = $cond['send_time'] ?: '09:00:00';

                if ($direction === 'immediate') {
                    $schedAt = date('Y-m-d H:i:s');
                } elseif ($direction === 'on_date' && !empty($cond['specific_date'])) {
                    $schedAt = $cond['specific_date'] . ' ' . $sendTime;
                } elseif ($direction === 'before') {
                    $schedAt = date('Y-m-d', strtotime($apptDate . ' -' . $days . ' days')) . ' ' . $sendTime;
                } elseif ($direction === 'after') {
                    $schedAt = date('Y-m-d', strtotime($apptDate . ' +' . $days . ' days')) . ' ' . $sendTime;
                } elseif ($direction === 'today') {
                    $schedAt = $apptDate . ' ' . $sendTime;
                } else {
                    $schedAt = date('Y-m-d H:i:s');
                }

                $appt['course_type'] = $appt['appt_course_type'] ?? '';
                $rendered = smsReplaceVars($cond['body_text'], $appt, $extraVars);

                try {
                    $this->db->prepare("
                        INSERT INTO sms_queue
                            (template_id, condition_id, appointment_id, lead_id,
                             entity_type, entity_id,
                             recipient_name, phone_number, rendered_message, sender_name,
                             trigger_source, triggered_status, rule_name, template_name_snapshot,
                             course_date, scheduled_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                    ")->execute([
                        (int)$cond['template_id'],
                        (int)$cond['condition_id'],
                        $apptId,
                        (int)$appt['lead_id'],
                        'appointment',
                        $apptId,
                        trim($appt['first_name'] . ' ' . $appt['last_name']),
                        $phone,
                        $rendered,
                        $cond['sender_name'],
                        'status_change',
                        $newStatus,
                        $ruleName,
                        $cond['template_name'],
                        $apptDate ?: null,
                        $schedAt,
                    ]);
                    $out['queued']++;
                } catch (Throwable $e) {
                    error_log('SmsConditionService::trigger insert: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            error_log('SmsConditionService::triggerOnStatusChange: ' . $e->getMessage());
        }
        return $out;
    }

    // ── Trigger on lead status change (forms category only) ───────────────────────

    /**
     * Fire SMS automation rules when a lead's status changes.
     * Mirrors email_trigger.php::triggerEmailsOnLeadStatusChange but for SMS.
     *
     * @return array{queued:int, skipped_dupes:list<array>}
     */
    public function triggerOnLeadStatusChange(int $leadId, string $newStatus, bool $forceResend = false): array
    {
        $out = ['queued' => 0, 'skipped_dupes' => []];
        try {
            // 'forms' and 'orders' category templates — both use lead status as the trigger
            $cStmt = $this->db->prepare("
                SELECT t.id AS template_id, t.name AS template_name,
                       t.body_text, t.sender_name,
                       c.id AS condition_id, c.attendance_status,
                       c.days_after, c.send_time, c.specific_date,
                       COALESCE(c.direction, 'immediate') AS direction,
                       COALESCE(c.send_once_per_lead, 0)  AS send_once_per_lead,
                       COALESCE(c.is_active, 1)            AS is_active
                FROM   sms_templates t
                JOIN   sms_conditions c ON c.template_id = t.id
                WHERE  t.is_active = 1
                  AND  COALESCE(c.is_active, 1) = 1
                  AND  COALESCE(t.category, 'orders') IN ('forms', 'orders')
                  AND  (c.attendance_status = ? OR c.attendance_status IS NULL)
            ");
            $cStmt->execute([$newStatus]);
            $conditions = $cStmt->fetchAll();
            if (!$conditions) return $out;

            // Lead row — must have a phone number
            $lStmt = $this->db->prepare("SELECT * FROM leads WHERE id = ? AND phone IS NOT NULL AND phone <> ''");
            $lStmt->execute([$leadId]);
            $leadRow = $lStmt->fetch();
            if (!$leadRow) return $out;

            require_once __DIR__ . '/helpers.php';
            $phone = formatPhoneE164($leadRow['phone'], $this->getDefaultCountryCode());
            if (empty($phone)) return $out;

            foreach ($conditions as $cond) {
                $ruleName = self::ruleName($cond['template_name'], $cond);

                // Dedup: one entry per (lead + condition + triggered_status) with no appointment
                $dupStmt = $this->db->prepare("
                    SELECT 1 FROM sms_queue
                    WHERE lead_id = ? AND condition_id = ? AND triggered_status = ? AND appointment_id IS NULL
                    LIMIT 1
                ");
                $dupStmt->execute([$leadId, (int)$cond['condition_id'], $newStatus]);
                if ($dupStmt->fetchColumn() && !$forceResend) {
                    $out['skipped_dupes'][] = [
                        'template_id'   => (int)$cond['template_id'],
                        'condition_id'  => (int)$cond['condition_id'],
                        'template_name' => $cond['template_name'],
                        'rule_name'     => $ruleName,
                    ];
                    continue;
                }

                $direction  = $cond['direction'] ?? 'immediate';
                $sendTime   = $cond['send_time'] ?: '09:00:00';
                $days       = (int)($cond['days_after'] ?? 0);
                $anchorDate = !empty($leadRow['created_at'])
                    ? date('Y-m-d', strtotime($leadRow['created_at']))
                    : date('Y-m-d');

                if ($direction === 'immediate') {
                    $schedAt = date('Y-m-d H:i:s');
                } elseif ($direction === 'on_date' && !empty($cond['specific_date'])) {
                    $schedAt = $cond['specific_date'] . ' ' . $sendTime;
                } elseif ($direction === 'after') {
                    $schedAt = date('Y-m-d', strtotime($anchorDate . ' +' . $days . ' days')) . ' ' . $sendTime;
                } elseif ($direction === 'today') {
                    $schedAt = $anchorDate . ' ' . $sendTime;
                } else {
                    $schedAt = $anchorDate . ' ' . $sendTime;
                }

                $dataRow = [
                    'first_name'        => $leadRow['first_name'] ?? '',
                    'last_name'         => $leadRow['last_name']  ?? '',
                    'email'             => $leadRow['email']       ?? '',
                    'phone'             => $leadRow['phone']       ?? '',
                    'preferred_name'    => $leadRow['preferred_name'] ?? '',
                    'qualification'     => $leadRow['qualification']  ?? '',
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

                $rendered      = smsReplaceVars($cond['body_text'], $dataRow);
                $recipientName = trim(($leadRow['first_name'] ?? '') . ' ' . ($leadRow['last_name'] ?? ''));

                try {
                    $this->db->prepare("
                        INSERT INTO sms_queue
                            (template_id, condition_id, appointment_id, lead_id,
                             entity_type, entity_id,
                             recipient_name, phone_number, rendered_message, sender_name,
                             trigger_source, triggered_status, rule_name, template_name_snapshot,
                             scheduled_at)
                        VALUES (?, ?, NULL, ?, 'lead', ?, ?, ?, ?, ?, 'status_change', ?, ?, ?, ?)
                    ")->execute([
                        (int)$cond['template_id'],
                        (int)$cond['condition_id'],
                        $leadId,
                        $leadId,
                        $recipientName ?: null,
                        $phone,
                        $rendered,
                        $cond['sender_name'],
                        $newStatus,
                        $ruleName,
                        $cond['template_name'],
                        $schedAt,
                    ]);
                    $out['queued']++;
                } catch (Throwable $e) {
                    error_log('SmsConditionService::triggerOnLeadStatusChange insert: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            error_log('SmsConditionService::triggerOnLeadStatusChange: ' . $e->getMessage());
        }
        return $out;
    }

    // ── Cancel pending SMS by queue IDs ───────────────────────────────────────────

    public function cancelPending(array $queueIds): int
    {
        if (empty($queueIds)) return 0;
        $ids = array_values(array_map('intval', $queueIds));
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $this->db->prepare("DELETE FROM sms_queue WHERE id IN ({$ph}) AND status='pending'");
            $stmt->execute($ids);
            return $stmt->rowCount();
        } catch (Throwable $e) {
            error_log('SmsConditionService::cancelPending: ' . $e->getMessage());
            return 0;
        }
    }
}

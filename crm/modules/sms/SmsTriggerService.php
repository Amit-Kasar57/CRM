<?php
/**
 * @deprecated Use includes/sms_trigger.php (procedural API) +
 *             modules/sms/SmsConditionService.php (condition-based engine).
 *
 * Kept as a thin shim for any caller still referencing the event-key
 * trigger model. The event-rules table sms_trigger_rules has been retired in
 * favour of the unified email/SMS condition model in sms_conditions.
 *
 * On first access, includes/sms_trigger.php migrates any enabled legacy rules
 * into equivalent immediate-direction conditions, so existing setups keep
 * firing without admin intervention.
 */

class SmsTriggerService
{
    private PDO $db;

    // Appointment status value → canonical event key
    private static $eventMap = [
        'confirmed' => 'appointment.confirmed',
        'paid'      => 'appointment.paid',
        'attended'  => 'appointment.attended',
        'cancelled' => 'appointment.cancelled',
        'no-show'   => 'appointment.no-show',
        'pending'   => 'appointment.pending',
    ];

    public static function getEventKeys(): array
    {
        return [
            'appointment.confirmed' => 'Appointment Confirmed',
            'appointment.paid'      => 'Appointment Paid',
            'appointment.attended'  => 'Appointment Attended',
            'appointment.cancelled' => 'Appointment Cancelled',
            'appointment.no-show'   => 'Appointment No-Show',
        ];
    }

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->ensureTables();
    }

    private function ensureTables(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS `sms_trigger_rules` (
            `id`          INT AUTO_INCREMENT PRIMARY KEY,
            `event_key`   VARCHAR(50)  NOT NULL,
            `template_id` INT          DEFAULT NULL,
            `is_enabled`  TINYINT(1)   NOT NULL DEFAULT 0,
            `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_event_key` (`event_key`),
            INDEX `idx_template` (`template_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Seed known event keys so the settings UI always shows all events
        foreach (array_keys(self::getEventKeys()) as $key) {
            $this->db->prepare(
                "INSERT IGNORE INTO sms_trigger_rules (event_key, is_enabled) VALUES (?, 0)"
            )->execute([$key]);
        }
    }

    public function getRules(): array
    {
        return $this->db->query("
            SELECT r.*, COALESCE(t.name, '') AS template_name,
                   COALESCE(t.is_active, 0) AS template_is_active
            FROM sms_trigger_rules r
            LEFT JOIN sms_templates t ON t.id = r.template_id
            ORDER BY r.event_key
        ")->fetchAll();
    }

    public function getRule(string $eventKey): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM sms_trigger_rules WHERE event_key = ? LIMIT 1");
        $stmt->execute([$eventKey]);
        return $stmt->fetch() ?: null;
    }

    public function setRule(string $eventKey, ?int $templateId, bool $enabled): void
    {
        $this->db->prepare("
            INSERT INTO sms_trigger_rules (event_key, template_id, is_enabled)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE template_id = VALUES(template_id), is_enabled = VALUES(is_enabled),
                                    updated_at  = CURRENT_TIMESTAMP
        ")->execute([$eventKey, $templateId, $enabled ? 1 : 0]);
    }

    /**
     * Dry-run: returns the matching SMS rule and any existing sent/pending SMS
     * for this appointment + status change, WITHOUT queuing anything.
     * Used by the UI to prompt the user before sending.
     *
     * @return array{
     *   matching_rule: array|null,
     *   existing_sent: list<array>,
     *   existing_pending: list<array>
     * }
     */
    public function checkForStatusChange(int $apptId, string $newStatus): array
    {
        $out = ['matching_rule' => null, 'existing_sent' => [], 'existing_pending' => []];

        $eventKey = self::$eventMap[$newStatus] ?? null;
        if (!$eventKey) return $out;

        $rule = $this->getRule($eventKey);
        if (!$rule || !$rule['is_enabled'] || empty($rule['template_id'])) return $out;

        $tmplStmt = $this->db->prepare(
            "SELECT id, name FROM sms_templates WHERE id = ? AND is_active = 1 LIMIT 1"
        );
        $tmplStmt->execute([$rule['template_id']]);
        $template = $tmplStmt->fetch();
        if (!$template) return $out;

        // Appointment must have a reachable phone
        $aStmt = $this->db->prepare("
            SELECT a.id FROM appointments a
            JOIN   leads l ON l.id = a.lead_id
            WHERE  a.id = ? AND l.phone IS NOT NULL AND l.phone <> ''
        ");
        $aStmt->execute([$apptId]);
        if (!$aStmt->fetch()) return $out;

        $out['matching_rule'] = [
            'event_key'     => $eventKey,
            'rule_id'       => (int)$rule['id'],
            'template_id'   => (int)$template['id'],
            'template_name' => $template['name'],
        ];

        // Find existing sent / pending for this appointment + event
        $exStmt = $this->db->prepare("
            SELECT id, status, event_key, rendered_message, scheduled_at, sent_at
            FROM   sms_queue
            WHERE  entity_id = ? AND entity_type = 'appointment' AND event_key = ?
            ORDER  BY created_at DESC
        ");
        $exStmt->execute([$apptId, $eventKey]);
        foreach ($exStmt->fetchAll() as $row) {
            if ($row['status'] === 'sent') {
                $out['existing_sent'][] = $row;
            } elseif (in_array($row['status'], ['pending', 'processing'])) {
                $out['existing_pending'][] = $row;
            }
        }

        return $out;
    }

    /**
     * Called when an appointment status changes.
     * Queues an SMS for any matching enabled rule.
     *
     * @param bool $forceResend Skip dedup check — admin confirmed resend
     * @return array{queued: int, skipped: int}
     */
    public function handle(int $apptId, string $newStatus, bool $forceResend = false): array
    {
        $out = ['queued' => 0, 'skipped' => 0];

        $eventKey = self::$eventMap[$newStatus] ?? null;
        if (!$eventKey) return $out;

        $rule = $this->getRule($eventKey);
        if (!$rule || !$rule['is_enabled'] || empty($rule['template_id'])) return $out;

        // Load and validate template
        $tmplStmt = $this->db->prepare(
            "SELECT * FROM sms_templates WHERE id = ? AND is_active = 1 LIMIT 1"
        );
        $tmplStmt->execute([$rule['template_id']]);
        $template = $tmplStmt->fetch();
        if (!$template) return $out;

        // Load appointment + lead (must have a phone number)
        $aStmt = $this->db->prepare("
            SELECT a.id, a.appointment_date, a.course_type AS appt_course_type, a.status,
                   a.training_location, a.training_address, a.amount_paid, a.payment_method,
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
        $phone = formatPhoneE164($appt['phone']);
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

        // Dedup: same appointment + event already queued or sent (skip unless force)
        if (!$forceResend) {
            $dupStmt = $this->db->prepare("
                SELECT 1 FROM sms_queue
                WHERE entity_id=? AND entity_type='appointment' AND event_key=?
                  AND status IN ('pending','processing','sent')
                LIMIT 1
            ");
            $dupStmt->execute([$apptId, $eventKey]);
            if ($dupStmt->fetchColumn()) {
                $out['skipped']++;
                return $out;
            }
        }

        $appt['course_type'] = $appt['appt_course_type'] ?? '';
        $rendered = smsReplaceVars($template['body_text'], $appt, $extraVars);

        $this->db->prepare("
            INSERT INTO sms_queue
                (template_id, trigger_rule_id, event_key, entity_type, entity_id, lead_id,
                 recipient_name, phone_number, rendered_message, sender_name, scheduled_at)
            VALUES (?, ?, ?, 'appointment', ?, ?, ?, ?, ?, ?, NOW())
        ")->execute([
            (int)$template['id'],
            (int)$rule['id'],
            $eventKey,
            $apptId,
            (int)$appt['lead_id'],
            trim($appt['first_name'] . ' ' . $appt['last_name']),
            $phone,
            $rendered,
            $template['sender_name'],
        ]);

        $out['queued']++;
        return $out;
    }
}

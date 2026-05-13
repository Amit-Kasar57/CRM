<?php
/**
 * SMS queue management.
 * Responsibilities: insert jobs, fetch pending jobs, retry failed, mark sent/failed.
 */

class SmsQueueService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->ensureTables();
    }

    private function ensureTables(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS `sms_queue` (
            `id`                  INT AUTO_INCREMENT PRIMARY KEY,
            `template_id`         INT          DEFAULT NULL,
            `trigger_rule_id`     INT          DEFAULT NULL,
            `event_key`           VARCHAR(50)  DEFAULT NULL,
            `entity_type`         VARCHAR(30)  NOT NULL DEFAULT 'appointment',
            `entity_id`           INT          DEFAULT NULL,
            `lead_id`             INT          DEFAULT NULL,
            `recipient_name`      VARCHAR(255) DEFAULT NULL,
            `phone_number`        VARCHAR(30)  NOT NULL,
            `rendered_message`    TEXT         NOT NULL,
            `sender_name`         VARCHAR(11)  NOT NULL DEFAULT 'ExcelHear',
            `status`              ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
            `attempts`            INT          NOT NULL DEFAULT 0,
            `next_attempt_at`     DATETIME     DEFAULT NULL,
            `provider`            VARCHAR(30)  NOT NULL DEFAULT 'brevo',
            `provider_message_id` VARCHAR(100) DEFAULT NULL,
            `error_message`       TEXT         DEFAULT NULL,
            `scheduled_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `sent_at`             DATETIME     DEFAULT NULL,
            `created_at`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_status`    (`status`),
            INDEX `idx_scheduled` (`scheduled_at`),
            INDEX `idx_entity`    (`entity_type`, `entity_id`),
            INDEX `idx_lead`      (`lead_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function enqueue(array $data): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO sms_queue
                (template_id, trigger_rule_id, event_key, entity_type, entity_id, lead_id,
                 recipient_name, phone_number, rendered_message, sender_name, scheduled_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['template_id']     ?? null,
            $data['trigger_rule_id'] ?? null,
            $data['event_key']       ?? null,
            $data['entity_type']     ?? 'appointment',
            $data['entity_id']       ?? null,
            $data['lead_id']         ?? null,
            $data['recipient_name']  ?? null,
            $data['phone_number'],
            $data['rendered_message'],
            substr($data['sender_name'] ?? 'ExcelHear', 0, 11),
            $data['scheduled_at']    ?? date('Y-m-d H:i:s'),
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function isAlreadyQueued(int $entityId, string $entityType, string $eventKey, int $triggerRuleId): bool
    {
        $stmt = $this->db->prepare("
            SELECT 1 FROM sms_queue
            WHERE entity_id=? AND entity_type=? AND event_key=? AND trigger_rule_id=?
              AND status IN ('pending','processing','sent')
            LIMIT 1
        ");
        $stmt->execute([$entityId, $entityType, $eventKey, $triggerRuleId]);
        return (bool)$stmt->fetchColumn();
    }

    public function claimForProcessing(int $id): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE sms_queue SET status='processing' WHERE id=? AND status='pending'"
        );
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function markSent(int $id, string $messageId, int $attempts): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->prepare("
            UPDATE sms_queue
            SET status='sent', sent_at=?, provider_message_id=?, attempts=?, error_message=NULL
            WHERE id=?
        ")->execute([$now, $messageId, $attempts, $id]);
    }

    public function markFailed(int $id, string $error, int $attempts): void
    {
        if ($attempts >= 3) {
            $this->db->prepare("
                UPDATE sms_queue SET status='failed', attempts=?, error_message=? WHERE id=?
            ")->execute([$attempts, $error, $id]);
        } else {
            $delays  = [1 => 5, 2 => 30];
            $minutes = $delays[$attempts] ?? 120;
            $nextAt  = date('Y-m-d H:i:s', strtotime('+' . $minutes . ' minutes'));
            $this->db->prepare("
                UPDATE sms_queue SET status='pending', attempts=?, next_attempt_at=?, error_message=? WHERE id=?
            ")->execute([$attempts, $nextAt, $error, $id]);
        }
    }

    public function recoverStuck(): void
    {
        $cutoff = date('Y-m-d H:i:s', strtotime('-30 minutes'));
        $this->db->exec("
            UPDATE sms_queue SET status='pending'
            WHERE status='processing' AND created_at < '{$cutoff}'
        ");
    }

    public function getPending(int $limit = 50): array
    {
        $now = date('Y-m-d H:i:s');
        $lim = (int)$limit;
        $stmt = $this->db->prepare("
            SELECT * FROM sms_queue
            WHERE status = 'pending'
              AND scheduled_at <= '{$now}'
              AND (next_attempt_at IS NULL OR next_attempt_at <= '{$now}')
            ORDER BY scheduled_at ASC
            LIMIT {$lim}
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getStats(): array
    {
        try {
            return $this->db->query("
                SELECT
                    COUNT(CASE WHEN status='pending'    THEN 1 END) AS pending,
                    COUNT(CASE WHEN status='processing' THEN 1 END) AS processing,
                    COUNT(CASE WHEN status='sent'       THEN 1 END) AS sent,
                    COUNT(CASE WHEN status='failed'     THEN 1 END) AS failed
                FROM sms_queue
            ")->fetch();
        } catch (Throwable $e) {
            return ['pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0];
        }
    }

    public function getPendingList(int $limit = 50): array
    {
        $lim = (int)$limit;
        return $this->db->query("
            SELECT q.*, COALESCE(t.name, '(deleted)') AS template_name
            FROM sms_queue q
            LEFT JOIN sms_templates t ON t.id = q.template_id
            WHERE q.status = 'pending'
            ORDER BY q.scheduled_at ASC
            LIMIT {$lim}
        ")->fetchAll();
    }

    public function getSentList(int $limit = 50): array
    {
        $lim = (int)$limit;
        return $this->db->query("
            SELECT q.*, COALESCE(t.name, '(deleted)') AS template_name
            FROM sms_queue q
            LEFT JOIN sms_templates t ON t.id = q.template_id
            WHERE q.status = 'sent'
            ORDER BY q.sent_at DESC
            LIMIT {$lim}
        ")->fetchAll();
    }

    public function getFailedList(int $limit = 50): array
    {
        $lim = (int)$limit;
        return $this->db->query("
            SELECT q.*, COALESCE(t.name, '(deleted)') AS template_name
            FROM sms_queue q
            LEFT JOIN sms_templates t ON t.id = q.template_id
            WHERE q.status = 'failed'
            ORDER BY q.created_at DESC
            LIMIT {$lim}
        ")->fetchAll();
    }

    public function cancelPending(int $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM sms_queue WHERE id=? AND status='pending'");
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function clearFailed(): void
    {
        $this->db->exec("DELETE FROM sms_queue WHERE status='failed'");
    }

    public function clearSent(): void
    {
        $this->db->exec("DELETE FROM sms_queue WHERE status='sent'");
    }
}

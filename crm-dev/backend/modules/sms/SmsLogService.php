<?php
/**
 * SMS log queries and admin reporting.
 * Read-only — no writes to any table.
 */

class SmsLogService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function getStats(): array
    {
        try {
            return $this->db->query("
                SELECT
                    COUNT(CASE WHEN status='pending'    THEN 1 END) AS pending,
                    COUNT(CASE WHEN status='sent'       THEN 1 END) AS sent,
                    COUNT(CASE WHEN status='failed'     THEN 1 END) AS failed
                FROM sms_queue
            ")->fetch();
        } catch (Throwable $e) {
            return ['pending' => 0, 'sent' => 0, 'failed' => 0];
        }
    }

    public function getRecentActivity(int $limit = 20): array
    {
        $lim = (int)$limit;
        try {
            return $this->db->query("
                SELECT q.*, COALESCE(t.name, '(deleted)') AS template_name
                FROM sms_queue q
                LEFT JOIN sms_templates t ON t.id = q.template_id
                ORDER BY q.created_at DESC
                LIMIT {$lim}
            ")->fetchAll();
        } catch (Throwable $e) {
            return [];
        }
    }
}

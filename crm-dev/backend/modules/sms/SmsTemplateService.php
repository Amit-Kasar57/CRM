<?php
/**
 * CRUD operations for SMS templates.
 * Business logic only — no provider calls, no UI output.
 */

class SmsTemplateService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->ensureTables();
    }

    private function ensureTables(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS `sms_templates` (
            `id`          INT AUTO_INCREMENT PRIMARY KEY,
            `category`    VARCHAR(20)   NOT NULL DEFAULT 'orders',
            `name`        VARCHAR(255)  NOT NULL,
            `slug`        VARCHAR(100)  NOT NULL DEFAULT '',
            `body_text`   TEXT          NOT NULL,
            `sender_name` VARCHAR(11)   NOT NULL DEFAULT 'ExcelHear',
            `is_active`   TINYINT(1)    NOT NULL DEFAULT 1,
            `created_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_is_active` (`is_active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Migrate: add category column if missing
        if (!$this->db->query("SHOW COLUMNS FROM `sms_templates` LIKE 'category'")->fetch()) {
            try { $this->db->exec("ALTER TABLE `sms_templates` ADD COLUMN `category` VARCHAR(20) NOT NULL DEFAULT 'orders' AFTER `id`"); } catch (Throwable $e) {}
        }
        // Migrate: receiver configuration columns
        if (!$this->db->query("SHOW COLUMNS FROM `sms_templates` LIKE 'receiver_type'")->fetch()) {
            try { $this->db->exec("ALTER TABLE `sms_templates` ADD COLUMN `receiver_type` VARCHAR(20) NOT NULL DEFAULT 'customer'"); } catch (Throwable $e) {}
        }
        if (!$this->db->query("SHOW COLUMNS FROM `sms_templates` LIKE 'receiver_other_numbers'")->fetch()) {
            try { $this->db->exec("ALTER TABLE `sms_templates` ADD COLUMN `receiver_other_numbers` TEXT DEFAULT NULL"); } catch (Throwable $e) {}
        }
    }

    public function getAll(): array
    {
        return $this->db->query(
            "SELECT * FROM sms_templates ORDER BY is_active DESC, name"
        )->fetchAll();
    }

    public function getActive(): array
    {
        return $this->db->query(
            "SELECT * FROM sms_templates WHERE is_active = 1 ORDER BY name"
        )->fetchAll();
    }

    public function getById(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM sms_templates WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function create(array $data): int
    {
        $cat          = in_array($data['category'] ?? '', ['forms', 'orders', 'schedule']) ? $data['category'] : 'orders';
        $receiverType = in_array($data['receiver_type'] ?? '', ['customer', 'other']) ? $data['receiver_type'] : 'customer';
        $stmt = $this->db->prepare(
            "INSERT INTO sms_templates (category, name, slug, body_text, sender_name, is_active, receiver_type, receiver_other_numbers) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $cat,
            trim($data['name']),
            $this->makeSlug(trim($data['name'])),
            trim($data['body_text']),
            substr(trim($data['sender_name'] ?? 'ExcelHear'), 0, 11),
            isset($data['is_active']) ? (int)$data['is_active'] : 1,
            $receiverType,
            $data['receiver_other_numbers'] ?? null,
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, array $data): bool
    {
        $cat          = in_array($data['category'] ?? '', ['forms', 'orders', 'schedule']) ? $data['category'] : 'orders';
        $receiverType = in_array($data['receiver_type'] ?? '', ['customer', 'other']) ? $data['receiver_type'] : 'customer';
        $stmt = $this->db->prepare(
            "UPDATE sms_templates SET category=?, name=?, body_text=?, sender_name=?, is_active=?, receiver_type=?, receiver_other_numbers=? WHERE id=?"
        );
        return $stmt->execute([
            $cat,
            trim($data['name']),
            trim($data['body_text']),
            substr(trim($data['sender_name'] ?? 'ExcelHear'), 0, 11),
            isset($data['is_active']) ? (int)$data['is_active'] : 1,
            $receiverType,
            $data['receiver_other_numbers'] ?? null,
            $id,
        ]);
    }

    public function toggle(int $id): void
    {
        $this->db->prepare("UPDATE sms_templates SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
    }

    public function delete(int $id): void
    {
        $this->db->prepare("DELETE FROM sms_templates WHERE id = ?")->execute([$id]);
    }

    private function makeSlug(string $name): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $name));
        $slug = trim($slug, '_') ?: 'template';
        $base = $slug;
        $i    = 1;
        while ($this->slugExists($slug)) {
            $slug = $base . '_' . $i++;
        }
        return $slug;
    }

    private function slugExists(string $slug): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM sms_templates WHERE slug = ? LIMIT 1");
        $stmt->execute([$slug]);
        return (bool)$stmt->fetchColumn();
    }
}

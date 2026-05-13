<?php
/**
 * Standalone Migration Script
 * Run this once to ensure your database has all required columns.
 * Access via: https://yourdomain.com/crm-dev/backend/database_update.php
 */
require_once __DIR__ . '/config.php';

function update_crm_database() {
    $db = getDB();
    $results = [];

    // Helper to check column existence
    $hasCol = function($table, $col) use ($db) {
        try {
            return $db->query("SHOW COLUMNS FROM `$table` LIKE '$col'")->rowCount() > 0;
        } catch (Exception $e) {
            return false;
        }
    };

    try {
        // 1. Update Leads Table Columns
        $leadsCols = [
            'shipping_address_line1' => "VARCHAR(255) DEFAULT NULL",
            'shipping_address_line2' => "VARCHAR(255) DEFAULT NULL",
            'shipping_city'          => "VARCHAR(100) DEFAULT NULL",
            'shipping_county'        => "VARCHAR(100) DEFAULT NULL",
            'shipping_postcode'      => "VARCHAR(20)  DEFAULT NULL",
            'shipping_country'       => "VARCHAR(100) DEFAULT NULL",
            'shipping_phone'         => "VARCHAR(30)  DEFAULT NULL",
            'preferred_name'         => "VARCHAR(255) DEFAULT NULL AFTER last_name",
            'submission_id'          => "VARCHAR(100) DEFAULT NULL AFTER source",
        ];
        foreach ($leadsCols as $col => $def) {
            if (!$hasCol('leads', $col)) {
                $db->exec("ALTER TABLE leads ADD COLUMN `$col` $def");
                $results[] = "Added leads.$col";
            }
        }

        // 2. Convert experience ENUM to VARCHAR
        $expType = $db->query(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'experience'"
        )->fetchColumn();
        if ($expType && stripos($expType, 'enum') !== false) {
            $db->exec("ALTER TABLE leads MODIFY COLUMN experience VARCHAR(255) DEFAULT NULL");
            $results[] = "Converted leads.experience from ENUM to VARCHAR";
        }

        // 3. Drop unique index on leads.email
        $emailIndexes = $db->query(
            "SHOW INDEX FROM leads WHERE Column_name = 'email' AND Non_unique = 0"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($emailIndexes as $idx) {
            if ($idx['Key_name'] !== 'PRIMARY') {
                $db->exec("ALTER TABLE leads DROP INDEX `{$idx['Key_name']}`");
                $results[] = "Dropped unique index on leads.email";
            }
        }
        
        // 4. Add index for submission_id
        try { 
            $db->exec("ALTER TABLE leads ADD INDEX idx_submission_id (submission_id)"); 
            $results[] = "Added index idx_submission_id on leads";
        } catch (Exception $e) {}

        // 5. Update Appointments Table Columns
        $apptCols = [
            'woo_product_name'  => "VARCHAR(255) DEFAULT NULL",
            'training_location' => "VARCHAR(255) DEFAULT NULL",
            'training_address'  => "TEXT         DEFAULT NULL",
            'woo_order_status'  => "VARCHAR(30)  DEFAULT NULL",
            'status_changed_at' => "DATETIME     DEFAULT NULL",
            'woo_fee_details'   => "TEXT         DEFAULT NULL",
            'appointment_time'  => "TIME         DEFAULT NULL AFTER appointment_date",
            'course_type'       => "VARCHAR(100) DEFAULT NULL AFTER duration",
        ];
        foreach ($apptCols as $col => $def) {
            if (!$hasCol('appointments', $col)) {
                $db->exec("ALTER TABLE appointments ADD COLUMN `$col` $def");
                $results[] = "Added appointments.$col";
            }
        }

        // 6. Create CRM Settings Table
        $db->exec("CREATE TABLE IF NOT EXISTS `crm_settings` (
            `setting_key`   VARCHAR(100) NOT NULL PRIMARY KEY,
            `setting_value` LONGTEXT     NOT NULL,
            `updated_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $results[] = "Ensured crm_settings table exists";

        // 7. Create WooCommerce Tables
        $db->exec("CREATE TABLE IF NOT EXISTS `woo_products` (
            `id`             INT AUTO_INCREMENT PRIMARY KEY,
            `woo_product_id` INT NOT NULL,
            `name`           VARCHAR(255) NOT NULL DEFAULT '',
            `location`       VARCHAR(255) NOT NULL DEFAULT '',
            `address`        TEXT NOT NULL DEFAULT '',
            `course_type`    VARCHAR(100) NOT NULL DEFAULT '',
            `duration`       VARCHAR(50)  NOT NULL DEFAULT '',
            `synced_at`      DATETIME DEFAULT NULL,
            UNIQUE KEY `idx_woo_product_id` (`woo_product_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $results[] = "Ensured woo_products table exists";

        $db->exec("CREATE TABLE IF NOT EXISTS `woo_product_attributes` (
            `id`             INT AUTO_INCREMENT PRIMARY KEY,
            `woo_product_id` INT NOT NULL,
            `attr_key`       VARCHAR(100) NOT NULL,
            `attr_label`     VARCHAR(255) NOT NULL DEFAULT '',
            `attr_value`     TEXT NOT NULL DEFAULT '',
            `updated_at`     DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_prod_key` (`woo_product_id`, `attr_key`),
            INDEX `idx_attr_key` (`attr_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $results[] = "Ensured woo_product_attributes table exists";

        $db->exec("CREATE TABLE IF NOT EXISTS `woo_attribute_registry` (
            `attr_key`      VARCHAR(100) NOT NULL PRIMARY KEY,
            `attr_label`    VARCHAR(255) NOT NULL DEFAULT '',
            `var_tag`       VARCHAR(150) NOT NULL DEFAULT '',
            `product_count` INT          NOT NULL DEFAULT 0,
            `last_seen_at`  DATETIME     DEFAULT NULL,
            `created_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $results[] = "Ensured woo_attribute_registry table exists";

        $db->exec("CREATE TABLE IF NOT EXISTS `appointment_attributes` (
            `id`             INT AUTO_INCREMENT PRIMARY KEY,
            `appointment_id` INT NOT NULL,
            `attr_key`       VARCHAR(100) NOT NULL,
            `attr_label`     VARCHAR(255) NOT NULL DEFAULT '',
            `attr_value`     TEXT NOT NULL DEFAULT '',
            UNIQUE KEY `uk_appt_key` (`appointment_id`, `attr_key`),
            INDEX `idx_appt` (`appointment_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $results[] = "Ensured appointment_attributes table exists";

        // 8. Create SMS Tables and Update SMS Queue Columns
        $db->exec("CREATE TABLE IF NOT EXISTS `sms_conditions` (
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
        $results[] = "Ensured sms_conditions table exists";

        $smsQueueCols = [
            'condition_id'           => "INT DEFAULT NULL",
            'appointment_id'         => "INT DEFAULT NULL",
            'triggered_status'       => "VARCHAR(50) DEFAULT NULL",
            'rule_name'              => "VARCHAR(255) DEFAULT NULL",
            'template_name_snapshot' => "VARCHAR(255) DEFAULT NULL",
            'trigger_source'         => "VARCHAR(30) DEFAULT NULL",
            'course_date'            => "DATE DEFAULT NULL",
        ];
        foreach ($smsQueueCols as $col => $def) {
            if (!$hasCol('sms_queue', $col)) {
                try {
                    $db->exec("ALTER TABLE `sms_queue` ADD COLUMN `$col` $def");
                    $results[] = "Added sms_queue.$col";
                } catch (Exception $e) {}
            }
        }

        // Back-fill appointment_id from entity_id for existing appointment-type rows
        try {
            $count = $db->exec("
                UPDATE sms_queue
                SET appointment_id = entity_id
                WHERE entity_type = 'appointment'
                  AND appointment_id IS NULL
                  AND entity_id IS NOT NULL
            ");
            if ($count > 0) $results[] = "Back-filled appointment_id in sms_queue ($count rows)";
        } catch (Exception $e) {}

        if (empty($results)) {
            echo "<h3>Database is already up to date! No changes needed.</h3>";
        } else {
            echo "<h3>Migration Successful:</h3><ul>";
            foreach ($results as $res) echo "<li>" . htmlspecialchars($res) . "</li>";
            echo "</ul>";
        }

    } catch (Exception $e) {
        echo "<h3 style='color:red;'>Migration Failed:</h3>";
        echo "<p>" . htmlspecialchars($e->getMessage()) . "</p>";
    }
}

echo "<div style='font-family:sans-serif; padding:20px; max-width:800px; margin:0 auto;'>";
echo "<h2>CRM Database Migration</h2>";
update_crm_database();
echo "<p style='margin-top:20px;'><a href='../frontend/index.php' style='padding:10px 15px; background:#4f46e5; color:white; text-decoration:none; border-radius:5px;'>Return to Dashboard</a></p>";
echo "</div>";

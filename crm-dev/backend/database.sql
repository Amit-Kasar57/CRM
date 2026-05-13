-- ============================================================
--  EarWax Removal CRM — Complete Database Setup
--  Version: 2.4  |  Compatible: MySQL 5.7+ / MariaDB 10.3+
--  Import this single file into phpMyAdmin on a fresh install.
--  DO NOT run this on an existing database — it will reset data.
--
--  Schema changelog vs v2.3:
--    sms_templates    : NEW — SMS template definitions
--    sms_conditions   : NEW — SMS automation rules
--    sms_queue        : NEW — outgoing SMS queue
--    email_queue      : + course_date (appointment date snapshot for queue list views)
--
--  Schema changelog vs v2.2 (v2.3):
--    appointments     : + status_changed_at (records when status last changed)
--    email_queue      : + rule_name (human-readable rule snapshot, survives deletion)
--                       + template_title_snapshot (template title snapshot)
--                       template_id / condition_id now nullable (SET NULL FKs)
--                       FKs to email_templates + email_conditions: CASCADE → SET NULL
--
--  Schema changelog vs v2.1 (v2.2):
--    email_templates  : + to_email (test-override recipient address)
--    appointments     : + appointment_time (synced from WooCommerce)
--
--  Schema changelog vs v1.0 (v2.1):
--    email_conditions : + direction, + send_once_per_lead, + specific_date,
--                       + is_active, + created_at
--    email_queue      : + lead_id, + trigger_source, + triggered_status,
--                       + attempts, + next_attempt_at, + last_error,
--                       + processing_started_at
--                       status ENUM now includes 'processing'
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';


-- ============================================================
-- TABLE: leads
-- Stores all student / prospect records
-- ============================================================
CREATE TABLE IF NOT EXISTS `leads` (
    `id`            INT AUTO_INCREMENT PRIMARY KEY,

    -- Personal
    `first_name`    VARCHAR(100)  NOT NULL,
    `last_name`     VARCHAR(100)  NOT NULL,
    `email`         VARCHAR(255)  NOT NULL,
    `phone`         VARCHAR(30)   DEFAULT NULL,
    `gender`        ENUM('Male','Female','Other','Prefer not to say') DEFAULT NULL,

    -- Certificate
    `preferred_name` VARCHAR(255) DEFAULT NULL,

    -- Address (Billing)
    `address_line1` VARCHAR(255)  DEFAULT NULL,
    `address_line2` VARCHAR(255)  DEFAULT NULL,
    `city`          VARCHAR(100)  DEFAULT NULL,
    `county`        VARCHAR(100)  DEFAULT NULL,
    `postcode`      VARCHAR(20)   DEFAULT NULL,
    `country`       VARCHAR(100)  DEFAULT 'United Kingdom',

    -- Address (Shipping)
    `shipping_address_line1` VARCHAR(255)  DEFAULT NULL,
    `shipping_address_line2` VARCHAR(255)  DEFAULT NULL,
    `shipping_city`          VARCHAR(100)  DEFAULT NULL,
    `shipping_county`        VARCHAR(100)  DEFAULT NULL,
    `shipping_postcode`      VARCHAR(20)   DEFAULT NULL,
    `shipping_country`       VARCHAR(100)  DEFAULT NULL,
    `shipping_phone`         VARCHAR(30)   DEFAULT NULL,

    -- Professional
    `qualification` VARCHAR(255)  DEFAULT NULL,
    `experience`    VARCHAR(255)  DEFAULT NULL,

    -- Lead management
    `status`        ENUM(
                        'new',
                        'enrolled',
                        'not_interested',
                        'planned_later',
                        'no_answer',
                        'refunded',
                        'closed'
                    ) NOT NULL DEFAULT 'new',
    `lead_date`     DATE          DEFAULT NULL,
    `archived`      TINYINT(1)    NOT NULL DEFAULT 0,

    -- Tracking / attribution
    `source`        VARCHAR(100)  DEFAULT NULL,
    `submission_id` VARCHAR(100)  DEFAULT NULL,
    `device_type`   VARCHAR(50)   DEFAULT NULL,

    -- Internal notes
    `notes`         TEXT          DEFAULT NULL,

    -- Timestamps
    `created_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_status`        (`status`),
    INDEX `idx_archived`      (`archived`),
    INDEX `idx_email`         (`email`),
    INDEX `idx_submission_id` (`submission_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: courses
-- Defines available earwax removal courses
-- ============================================================
CREATE TABLE IF NOT EXISTS `courses` (
    `id`           INT AUTO_INCREMENT PRIMARY KEY,
    `name`         VARCHAR(255)  NOT NULL,
    `location`     VARCHAR(255)  DEFAULT NULL,
    `course_type`  ENUM('Training Only','Training + Equipment','Equipment Only','Online') DEFAULT 'Training Only',
    `price`        DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `duration`     VARCHAR(50)   DEFAULT '1 day',
    `max_capacity` INT           DEFAULT 10,
    `description`  TEXT          DEFAULT NULL,
    `is_active`    TINYINT(1)    NOT NULL DEFAULT 1,
    `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_active` (`is_active`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: appointments
-- Bookings linking a lead to a course, with payment details
-- ============================================================
CREATE TABLE IF NOT EXISTS `appointments` (
    `id`               INT AUTO_INCREMENT PRIMARY KEY,
    `appointment_ref`  VARCHAR(50)   DEFAULT NULL UNIQUE,

    -- Relations
    `lead_id`          INT           NOT NULL,
    `course_id`        INT           NOT NULL,

    -- WooCommerce linkage
    `order_ref`        VARCHAR(50)   DEFAULT NULL,
    `woo_order_id`     VARCHAR(50)   DEFAULT NULL,
    `woo_order_status` VARCHAR(30)   DEFAULT NULL,
    `woo_product_name` VARCHAR(255)  DEFAULT NULL,   -- actual WC product name purchased

    -- Schedule
    `appointment_date` DATE          DEFAULT NULL,
    `appointment_time` TIME          DEFAULT NULL,   -- synced from WooCommerce order attributes
    `duration`         VARCHAR(50)   DEFAULT '1 day',
    `course_type`      VARCHAR(100)  DEFAULT NULL,

    -- Training venue (extracted from WooCommerce product attributes)
    `training_location` VARCHAR(255) DEFAULT NULL,
    `training_address`  TEXT         DEFAULT NULL,

    -- Payment
    `amount_paid`      DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `transaction_fee`  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `woo_fee_details`  TEXT          DEFAULT NULL,
    `payment_method`   VARCHAR(100)  DEFAULT NULL,
    `payment_ref`      VARCHAR(255)  DEFAULT NULL,
    `payment_date`     DATETIME      DEFAULT NULL,

    -- Status
    `status`           ENUM(
                           'pending',
                           'paid',
                           'confirmed',
                           'attended',
                           'cancelled',
                           'refunded',
                           'no-show'
                       ) NOT NULL DEFAULT 'pending',
    `archived`         TINYINT(1)    NOT NULL DEFAULT 0,

    -- Shipping Status
    `shipping_status`  ENUM(
                           'pending',
                           'processing',
                           'shipped',
                           'delivered',
                           'returned'
                       ) NOT NULL DEFAULT 'processing',
    `shipping_date`    DATE          DEFAULT NULL,

    -- Notes
    `notes`            TEXT          DEFAULT NULL,

    -- Timestamps
    `created_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `status_changed_at` DATETIME      DEFAULT NULL,   -- updated whenever status column changes

    -- Foreign keys
    CONSTRAINT `fk_appt_lead`   FOREIGN KEY (`lead_id`)   REFERENCES `leads`(`id`)   ON DELETE CASCADE,
    CONSTRAINT `fk_appt_course` FOREIGN KEY (`course_id`) REFERENCES `courses`(`id`) ON DELETE RESTRICT,

    INDEX `idx_lead_id`    (`lead_id`),
    INDEX `idx_course_id`  (`course_id`),
    INDEX `idx_appt_date`  (`appointment_date`),
    INDEX `idx_status`     (`status`),
    INDEX `idx_woo_order`  (`woo_order_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: activity_log
-- Audit trail of all actions on leads and appointments
-- ============================================================
CREATE TABLE IF NOT EXISTS `activity_log` (
    `id`             INT AUTO_INCREMENT PRIMARY KEY,
    `lead_id`        INT           DEFAULT NULL,
    `appointment_id` INT           DEFAULT NULL,
    `action`         VARCHAR(255)  NOT NULL,
    `description`    TEXT          DEFAULT NULL,
    `created_by`     VARCHAR(100)  NOT NULL DEFAULT 'system',
    `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `fk_log_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads`(`id`) ON DELETE SET NULL,

    INDEX `idx_lead_id` (`lead_id`),
    INDEX `idx_action`  (`action`(50))

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: crm_users
-- CRM admin and staff login accounts
-- ============================================================
CREATE TABLE IF NOT EXISTS `crm_users` (
    `id`            INT AUTO_INCREMENT PRIMARY KEY,
    `username`      VARCHAR(100)  NOT NULL UNIQUE,
    `password_hash` VARCHAR(255)  NOT NULL,
    `full_name`     VARCHAR(200)  DEFAULT NULL,
    `email`         VARCHAR(255)  DEFAULT NULL,
    `role`          ENUM('admin','staff') NOT NULL DEFAULT 'staff',
    `is_active`     TINYINT(1)    NOT NULL DEFAULT 1,
    `created_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_login`    DATETIME      DEFAULT NULL

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: crm_settings
-- System-wide key/value configuration settings
-- ============================================================
CREATE TABLE IF NOT EXISTS `crm_settings` (
    `setting_key`   VARCHAR(100) NOT NULL PRIMARY KEY,
    `setting_value` LONGTEXT     NOT NULL,
    `updated_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: email_templates
-- Admin-created email templates with tag-based personalisation
-- ============================================================
CREATE TABLE IF NOT EXISTS `email_templates` (
    `id`             INT AUTO_INCREMENT PRIMARY KEY,
    `category`       VARCHAR(20)   NOT NULL DEFAULT 'orders',  -- forms | orders | schedule
    `title`          VARCHAR(255)  NOT NULL,
    `subject`        VARCHAR(500)  NOT NULL,
    `from_name`      VARCHAR(255)  DEFAULT NULL,
    `from_email`     VARCHAR(255)  DEFAULT NULL,
    `reply_to_email` VARCHAR(255)  DEFAULT NULL,
    `to_email`       VARCHAR(255)  DEFAULT NULL,   -- test override; when set, all queue entries go to this address
    `body_html`      LONGTEXT      DEFAULT NULL,
    `attachments`    JSON          DEFAULT NULL,
    `attach_invoice_pdf` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1)    NOT NULL DEFAULT 1,
    `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_is_active` (`is_active`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: email_conditions
-- Sending rules for each email template (status, course type,
-- days after/before course, send time, direction, frequency)
-- ============================================================
CREATE TABLE IF NOT EXISTS `email_conditions` (
    `id`                 INT AUTO_INCREMENT PRIMARY KEY,
    `template_id`        INT           NOT NULL,
    `attendance_status`  VARCHAR(50)   DEFAULT NULL,   -- NULL = any status
    `course_type`        VARCHAR(100)  DEFAULT NULL,   -- NULL = any type
    `days_after`         INT           NOT NULL DEFAULT 0,
    `send_time`          TIME          NOT NULL DEFAULT '09:00:00',

    -- Trigger direction: when relative to the course date to fire
    `direction`          ENUM('after','before','today','immediate','on_date') NOT NULL DEFAULT 'after',
    `specific_date`      DATE          DEFAULT NULL,

    -- When 1: fires only once per lead (across all their bookings)
    -- When 0: fires once per appointment (default)
    `send_once_per_lead` TINYINT(1)    NOT NULL DEFAULT 0,
    `is_active`          TINYINT(1)    NOT NULL DEFAULT 1,

    -- Forward-only scoping: rule applies only to appointments created after this timestamp
    `created_at`         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `fk_econd_tmpl` FOREIGN KEY (`template_id`) REFERENCES `email_templates`(`id`) ON DELETE CASCADE,

    INDEX `idx_template_id` (`template_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: email_queue
-- Outgoing email queue — one row per recipient per rule match.
-- Status lifecycle: pending → processing → sent / failed
-- Failed entries are retried up to 3 times with back-off delays.
-- ============================================================
CREATE TABLE IF NOT EXISTS `email_queue` (
    `id`                     INT AUTO_INCREMENT PRIMARY KEY,
    `template_id`            INT           DEFAULT NULL,   -- SET NULL on template delete
    `appointment_id`         INT           NOT NULL,
    `condition_id`           INT           DEFAULT NULL,   -- SET NULL on condition delete

    -- Lead shortcut (backfilled from appointments.lead_id; used for once-per-lead dedup)
    `lead_id`                INT           DEFAULT NULL,

    -- Attribution: what triggered this queue entry
    `trigger_source`         VARCHAR(30)   NOT NULL DEFAULT 'cron',   -- 'cron' | 'status_change'
    `triggered_status`       VARCHAR(50)   DEFAULT NULL,

    -- Snapshots — survive template/condition deletion, keep queue history readable
    `rule_name`               VARCHAR(255) DEFAULT NULL,
    `template_title_snapshot` VARCHAR(255) DEFAULT NULL,

    `recipient_email`        VARCHAR(255)  NOT NULL,
    `recipient_name`         VARCHAR(255)  DEFAULT NULL,
    `subject`                VARCHAR(500)  NOT NULL,
    `body_html`              LONGTEXT      NOT NULL,   -- tags already replaced at queue time

    `cc_emails`              TEXT          DEFAULT NULL,
    `bcc_emails`             TEXT          DEFAULT NULL,

    -- Status lifecycle
    `status`                 ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',

    -- Retry tracking
    `attempts`               INT           NOT NULL DEFAULT 0,
    `next_attempt_at`        DATETIME      DEFAULT NULL,
    `last_error`             TEXT          DEFAULT NULL,
    `processing_started_at`  DATETIME      DEFAULT NULL,
    `error_message`          TEXT          DEFAULT NULL,   -- legacy alias kept for compatibility

    -- Date snapshot for queue list view (avoids JOIN to appointments just for display)
    `course_date`            DATE          DEFAULT NULL,

    `scheduled_at`           DATETIME      NOT NULL,
    `sent_at`                DATETIME      DEFAULT NULL,
    `created_at`             DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `fk_eq_tmpl` FOREIGN KEY (`template_id`)    REFERENCES `email_templates`(`id`)  ON DELETE SET NULL,
    CONSTRAINT `fk_eq_appt` FOREIGN KEY (`appointment_id`) REFERENCES `appointments`(`id`)     ON DELETE CASCADE,
    CONSTRAINT `fk_eq_cond` FOREIGN KEY (`condition_id`)   REFERENCES `email_conditions`(`id`) ON DELETE SET NULL,

    INDEX `idx_eq_status`       (`status`),
    INDEX `idx_eq_scheduled_at` (`scheduled_at`),
    INDEX `idx_eq_appt_id`      (`appointment_id`),
    INDEX `idx_eq_lead_id`      (`lead_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: sms_templates
-- Admin-created SMS templates with tag-based personalisation
-- ============================================================
CREATE TABLE IF NOT EXISTS `sms_templates` (
    `id`          INT AUTO_INCREMENT PRIMARY KEY,
    `name`        VARCHAR(255)  NOT NULL,
    `slug`        VARCHAR(100)  NOT NULL DEFAULT '',
    `body_text`   TEXT          NOT NULL,
    `sender_name` VARCHAR(11)   NOT NULL DEFAULT 'ExcelHear',   -- Brevo enforces 11-char max
    `is_active`   TINYINT(1)    NOT NULL DEFAULT 1,
    `created_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX `idx_sms_tmpl_active` (`is_active`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: sms_conditions
-- Sending rules for each SMS template. Mirrors email_conditions
-- structure exactly so the same editor UI and trigger logic applies.
-- ============================================================
CREATE TABLE IF NOT EXISTS `sms_conditions` (
    `id`                 INT AUTO_INCREMENT PRIMARY KEY,
    `template_id`        INT           NOT NULL,
    `attendance_status`  VARCHAR(50)   DEFAULT NULL,   -- NULL = any status
    `course_type`        VARCHAR(100)  DEFAULT NULL,   -- NULL = any type
    `days_after`         INT           NOT NULL DEFAULT 0,
    `send_time`          TIME          NOT NULL DEFAULT '09:00:00',

    `direction`          ENUM('after','before','today','immediate','on_date') NOT NULL DEFAULT 'after',
    `specific_date`      DATE          DEFAULT NULL,

    -- When 1: fires only once per lead (across all their bookings)
    `send_once_per_lead` TINYINT(1)    NOT NULL DEFAULT 0,
    `is_active`          TINYINT(1)    NOT NULL DEFAULT 1,

    -- Forward-only scoping: rule applies only to appointments created after this timestamp
    `created_at`         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `fk_sms_cond_tmpl` FOREIGN KEY (`template_id`) REFERENCES `sms_templates`(`id`) ON DELETE CASCADE,

    INDEX `idx_sms_cond_tmpl` (`template_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: sms_queue
-- Outgoing SMS queue — one row per recipient per rule match.
-- Status lifecycle: pending → processing → sent / failed
-- Provider: Brevo SMS API
-- ============================================================
CREATE TABLE IF NOT EXISTS `sms_queue` (
    `id`                  INT AUTO_INCREMENT PRIMARY KEY,
    `template_id`         INT           DEFAULT NULL,
    `condition_id`        INT           DEFAULT NULL,   -- FK to sms_conditions (nullable)

    -- Legacy trigger fields (kept for compatibility with older queue entries)
    `trigger_rule_id`     INT           DEFAULT NULL,
    `event_key`           VARCHAR(50)   DEFAULT NULL,

    -- Entity reference
    `entity_type`         VARCHAR(30)   NOT NULL DEFAULT 'appointment',
    `entity_id`           INT           DEFAULT NULL,
    `appointment_id`      INT           DEFAULT NULL,   -- explicit backfill of entity_id for appointment rows
    `lead_id`             INT           DEFAULT NULL,

    `recipient_name`      VARCHAR(255)  DEFAULT NULL,
    `phone_number`        VARCHAR(30)   NOT NULL,
    `rendered_message`    TEXT          NOT NULL,   -- tags already replaced at queue time
    `sender_name`         VARCHAR(11)   NOT NULL DEFAULT 'ExcelHear',

    -- Status lifecycle
    `status`              ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
    `attempts`            INT           NOT NULL DEFAULT 0,
    `next_attempt_at`     DATETIME      DEFAULT NULL,

    -- Provider tracking
    `provider`            VARCHAR(30)   NOT NULL DEFAULT 'brevo',
    `provider_message_id` VARCHAR(100)  DEFAULT NULL,
    `error_message`       TEXT          DEFAULT NULL,

    -- Attribution
    `trigger_source`      VARCHAR(30)   DEFAULT NULL,   -- 'cron' | 'status_change'
    `triggered_status`    VARCHAR(50)   DEFAULT NULL,

    -- Snapshots — survive template/condition deletion
    `rule_name`              VARCHAR(255) DEFAULT NULL,
    `template_name_snapshot` VARCHAR(255) DEFAULT NULL,

    -- Date snapshot for queue list view
    `course_date`         DATE          DEFAULT NULL,

    `scheduled_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `sent_at`             DATETIME      DEFAULT NULL,
    `created_at`          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX `idx_sms_status`    (`status`),
    INDEX `idx_sms_scheduled` (`scheduled_at`),
    INDEX `idx_sms_entity`    (`entity_type`, `entity_id`),
    INDEX `idx_sms_appt_id`   (`appointment_id`),
    INDEX `idx_sms_lead`      (`lead_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: woo_products
-- WooCommerce product master list synced from the bridge plugin.
-- Fixed columns (location, address, course_type, duration) are
-- populated from matching WC attributes for backward compatibility.
-- All attributes are also stored in woo_product_attributes.
-- ============================================================
CREATE TABLE IF NOT EXISTS `woo_products` (
    `id`             INT AUTO_INCREMENT PRIMARY KEY,
    `woo_product_id` INT           NOT NULL,
    `name`           VARCHAR(255)  NOT NULL DEFAULT '',
    `location`       VARCHAR(255)  NOT NULL DEFAULT '',
    `address`        TEXT          NOT NULL DEFAULT '',
    `course_type`    VARCHAR(100)  NOT NULL DEFAULT '',
    `duration`       VARCHAR(50)   NOT NULL DEFAULT '',
    `synced_at`      DATETIME      DEFAULT NULL,

    UNIQUE KEY `idx_woo_product_id` (`woo_product_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: woo_product_attributes
-- Dynamic attribute store — one row per attribute per product.
-- Drives the {{Attr_XxxYyy}} variable system in email/SMS templates.
-- ============================================================
CREATE TABLE IF NOT EXISTS `woo_product_attributes` (
    `id`             INT AUTO_INCREMENT PRIMARY KEY,
    `woo_product_id` INT           NOT NULL,
    `attr_key`       VARCHAR(100)  NOT NULL,
    `attr_label`     VARCHAR(255)  NOT NULL DEFAULT '',
    `attr_value`     TEXT          NOT NULL DEFAULT '',
    `updated_at`     DATETIME      DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY `uk_prod_key` (`woo_product_id`, `attr_key`),
    INDEX `idx_attr_key`     (`attr_key`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: woo_attribute_registry
-- Global registry of every attribute key ever seen across all
-- products. Used to populate variable-tag dropdowns in templates.
-- ============================================================
CREATE TABLE IF NOT EXISTS `woo_attribute_registry` (
    `attr_key`      VARCHAR(100)  NOT NULL PRIMARY KEY,
    `attr_label`    VARCHAR(255)  NOT NULL DEFAULT '',
    `var_tag`       VARCHAR(150)  NOT NULL DEFAULT '',
    `product_count` INT           NOT NULL DEFAULT 0,
    `last_seen_at`  DATETIME      DEFAULT NULL,
    `created_at`    DATETIME      DEFAULT CURRENT_TIMESTAMP

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE: appointment_attributes
-- Per-appointment snapshot of product attributes copied at
-- order-sync time. Lets templates render {{Attr_XxxYyy}} tags
-- even if the product is later updated or deleted.
-- ============================================================
CREATE TABLE IF NOT EXISTS `appointment_attributes` (
    `id`             INT AUTO_INCREMENT PRIMARY KEY,
    `appointment_id` INT           NOT NULL,
    `attr_key`       VARCHAR(100)  NOT NULL,
    `attr_label`     VARCHAR(255)  NOT NULL DEFAULT '',
    `attr_value`     TEXT          NOT NULL DEFAULT '',

    UNIQUE KEY `uk_appt_key` (`appointment_id`, `attr_key`),
    INDEX `idx_appt`         (`appointment_id`),

    CONSTRAINT `fk_appt_attr_appt` FOREIGN KEY (`appointment_id`)
        REFERENCES `appointments`(`id`) ON DELETE CASCADE

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


SET FOREIGN_KEY_CHECKS = 1;


-- ============================================================
-- SEED DATA
-- Default admin account + one starter course
-- Login: username = exceladmin  |  password = Excelhearing#123*
-- The login page refreshes this seed password hash on first load.
-- ============================================================

-- Default admin user
INSERT INTO `crm_users` (`username`, `password_hash`, `full_name`, `email`, `role`) VALUES
(
    'exceladmin',
    '$2y$10$A2u8WIJF7eohtK2bo0DPLOSeo.1pWtSefLIDlgfb66SWE6sgEqIrC',
    'Excel Admin',
    'admin@excelhearing.co.uk',
    'admin'
);

-- Default starter course (update name/location/price to match your actual course)
INSERT INTO `courses` (`id`, `name`, `location`, `course_type`, `price`, `duration`, `max_capacity`, `description`) VALUES
(
    1,
    'Earwax Removal Course',
    'Southampton',
    'Training + Equipment',
    1250.00,
    '1 day',
    12,
    'Comprehensive earwax removal training course including hands-on practical training and full equipment package.'
);


-- ============================================================
-- DONE
-- All 15 tables created. Import complete.
-- Next steps:
--   1. Upload the CRM files to your hosting
--   2. Update config.php with your DB credentials
--   3. Visit your CRM URL and log in with exceladmin / Excelhearing#123*
--   4. Go to Settings to change the username and password
-- ============================================================

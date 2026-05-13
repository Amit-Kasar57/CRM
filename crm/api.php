<?php
/**
 * EarWax CRM — Secure REST API Endpoint
 * Receives order sync requests from the WooCommerce bridge plugin.
 * Authentication: API key in X-CRM-API-Key header (never DB credentials).
 */

define('CRM_API', true);
require_once __DIR__ . '/config.php';

// ── CORS & Headers ────────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// Allow requests from any origin (plugin sends server-to-server)
// Restrict to your domain in production if desired
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET');
header('Access-Control-Allow-Headers: X-CRM-API-Key, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ── Rate limiting (basic — 60 req/min per IP) ─────────────────────────────
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$rl_key = 'rl_' . md5($ip);
$rl_file = sys_get_temp_dir() . '/' . $rl_key . '.json';
$rl_limit = 200;
$rl_window = 60;

if (file_exists($rl_file)) {
    $rl = json_decode(file_get_contents($rl_file), true);
    if (time() - $rl['ts'] < $rl_window) {
        if ($rl['count'] >= $rl_limit) {
            http_response_code(429);
            die(json_encode(['success' => false, 'error' => 'Rate limit exceeded. Try again in a minute.']));
        }
        $rl['count']++;
    } else {
        $rl = ['ts' => time(), 'count' => 1];
    }
} else {
    $rl = ['ts' => time(), 'count' => 1];
}
file_put_contents($rl_file, json_encode($rl));

// ── API Key Authentication ─────────────────────────────────────────────────
function api_response(bool $success, string $message, array $data = [], int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['success' => $success, 'message' => $message, 'data' => $data]);
    exit;
}

$incoming_key = $_SERVER['HTTP_X_CRM_API_KEY'] ?? ($_GET['api_key'] ?? '');

$stored_key = get_option_direct('crm_api_key');

if (empty($stored_key)) {
    api_response(false, 'API key not configured. Generate one in CRM → Settings.', [], 503);
}

if (empty($incoming_key) || !hash_equals($stored_key, $incoming_key)) {
    // Log failed attempt
    error_log('[CRM API] Unauthorised request from ' . $ip . ' — invalid API key');
    api_response(false, 'Unauthorised. Invalid or missing API key.', [], 401);
}

// ── Route requests ────────────────────────────────────────────────────────
// ── One-time schema migrations ────────────────────────────────────────────
(function () {
    try {
        $db = getDB();
        // Drop UNIQUE constraint on leads.email — duplicates are now allowed;
        // dedup is handled by order_id / submission_id only.
        $rows = $db->query(
            "SHOW INDEX FROM leads WHERE Column_name = 'email' AND Non_unique = 0"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if ($row['Key_name'] !== 'PRIMARY') {
                $db->exec("ALTER TABLE leads DROP INDEX `{$row['Key_name']}`");
            }
        }
    } catch (Exception $e) {
        error_log('[CRM Migration] ' . $e->getMessage());
    }
})();

// ── Migration: experience ENUM → VARCHAR + shipping address columns ─────────
(function () {
    try {
        $db = getDB();

        // 1. Convert experience from ENUM to VARCHAR(255) if it's still an ENUM
        $col = $db->query(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME   = 'leads'
               AND COLUMN_NAME  = 'experience'"
        )->fetchColumn();
        if ($col && stripos($col, 'enum') !== false) {
            $db->exec("ALTER TABLE leads MODIFY COLUMN experience VARCHAR(255) DEFAULT NULL");
            error_log('[CRM Migration] Converted leads.experience from ENUM to VARCHAR(255)');
        }

        // 2. Add shipping address columns if they don't exist yet
        $existingCols = $db->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads'"
        )->fetchAll(PDO::FETCH_COLUMN);

        $shippingCols = [
            'shipping_address_line1' => "VARCHAR(255) DEFAULT NULL",
            'shipping_address_line2' => "VARCHAR(255) DEFAULT NULL",
            'shipping_city'          => "VARCHAR(100) DEFAULT NULL",
            'shipping_county'        => "VARCHAR(100) DEFAULT NULL",
            'shipping_postcode'      => "VARCHAR(20)  DEFAULT NULL",
            'shipping_country'       => "VARCHAR(100) DEFAULT NULL",
            'shipping_phone'         => "VARCHAR(30)  DEFAULT NULL",
        ];
        foreach ($shippingCols as $colName => $colDef) {
            if (!in_array($colName, $existingCols)) {
                $db->exec("ALTER TABLE leads ADD COLUMN `$colName` $colDef");
                error_log("[CRM Migration] Added leads.$colName");
            }
        }
        // 3. Add shipping tracking columns to appointments if they don't exist yet
        $apptCols = $db->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments'"
        )->fetchAll(PDO::FETCH_COLUMN);

        $apptShippingCols = [
            'shipping_status'        => "ENUM('pending', 'processing', 'shipped', 'delivered', 'returned') NOT NULL DEFAULT 'processing'",
            'shipping_date'          => "DATE DEFAULT NULL",
            'shipping_first_name'    => "VARCHAR(255) DEFAULT NULL",
            'shipping_last_name'     => "VARCHAR(255) DEFAULT NULL",
            'shipping_address_line1' => "VARCHAR(255) DEFAULT NULL",
            'shipping_address_line2' => "VARCHAR(255) DEFAULT NULL",
            'shipping_city'          => "VARCHAR(100) DEFAULT NULL",
            'shipping_county'        => "VARCHAR(100) DEFAULT NULL",
            'shipping_postcode'      => "VARCHAR(20)  DEFAULT NULL",
            'shipping_country'       => "VARCHAR(100) DEFAULT NULL",
            'shipping_phone'         => "VARCHAR(30)  DEFAULT NULL",
        ];
        foreach ($apptShippingCols as $colName => $colDef) {
            if (!in_array($colName, $apptCols)) {
                $db->exec("ALTER TABLE appointments ADD COLUMN `$colName` $colDef");
                error_log("[CRM Migration] Added appointments.$colName");
            }
        }

    } catch (Exception $e) {
        error_log('[CRM Migration Shipping] ' . $e->getMessage());
    }
})();

$action = $_GET['action'] ?? ($_POST['action'] ?? '');

switch ($action) {

    // ── Ping / health check ──────────────────────────────────────────────
    case 'ping':
        api_response(true, 'CRM API is online.', [
            'version' => CRM_VERSION,
            'timezone' => TIMEZONE,
            'time' => date('Y-m-d H:i:s'),
        ]);

    // ── Sync a single order ──────────────────────────────────────────────
    case 'sync_order':
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!$data || !isset($data['order'])) {
            api_response(false, 'Missing order payload.', [], 400);
        }
        $result = sync_order_data($data['order']);
        api_response($result['success'], $result['message'], $result['data'] ?? []);

    // ── Sync a batch of orders ───────────────────────────────────────────
    case 'sync_batch':
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        $orders = $data['orders'] ?? [];
        if (empty($orders) || !is_array($orders)) {
            api_response(false, 'Missing orders array.', [], 400);
        }
        $results = ['success' => 0, 'skipped' => 0, 'error' => 0, 'errors' => []];
        foreach ($orders as $order) {
            $r = sync_order_data($order);
            if ($r['success'])
                $results['success']++;
            elseif ($r['skipped'] ?? false)
                $results['skipped']++;
            else {
                $results['error']++;
                $results['errors'][] = 'Order #' . ($order['order_id'] ?? '?') . ': ' . $r['message'];
            }
        }
        api_response(true, 'Batch processed.', $results);

    // ── Get courses list (so plugin can map products → courses) ──────────
    case 'get_courses':
        $db = getDB();
        $courses = $db->query("SELECT id, name, location, course_type, price FROM courses WHERE is_active=1 ORDER BY name")->fetchAll();
        api_response(true, 'OK', ['courses' => $courses]);

    // ── Sync Elementor form lead ─────────────────────────────────────────
    case 'sync_elementor_lead':
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!$data || !isset($data['lead'])) {
            api_response(false, 'Missing lead payload.', [], 400);
        }
        $force = !empty($data['force']);
        $result = sync_elementor_lead_data($data['lead'], $force);
        api_response($result['success'], $result['message'], $result['data'] ?? []);

    // ── Sync WooCommerce product master list ─────────────────────────────
    case 'sync_products':
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        $products = $data['products'] ?? [];
        if (empty($products) || !is_array($products)) {
            api_response(false, 'Missing products array.', [], 400);
        }
        $result = sync_woo_products($products);
        api_response($result['success'], $result['message'], $result['data'] ?? []);

    // ── Get WooCommerce product master list (for CRM booking dropdown) ───
    case 'get_woo_products':
        $db = getDB();
        ensure_woo_products_table($db);
        $products = $db->query("SELECT * FROM woo_products ORDER BY name ASC")->fetchAll();
        api_response(true, 'OK', ['products' => $products]);

    // ── Update a single product in the master list (CRM internal) ────────
    case 'update_woo_product':
        $raw  = file_get_contents('php://input');
        $data = json_decode($raw, true);
        $pid  = (int)($data['id'] ?? 0);
        if (!$pid) api_response(false, 'Missing product id.', [], 400);
        $db = getDB();
        ensure_woo_products_table($db);
        $db->prepare("UPDATE woo_products SET name=?, location=?, address=?, course_type=?, duration=? WHERE id=?")
           ->execute([
               trim($data['name'] ?? ''),
               trim($data['location'] ?? ''),
               trim($data['address'] ?? ''),
               trim($data['course_type'] ?? ''),
               trim($data['duration'] ?? ''),
               $pid,
           ]);
        api_response(true, 'Product updated.');

    default:
        api_response(false, 'Unknown action: ' . htmlspecialchars($action), [], 400);
}

// ════════════════════════════════════════════════════════════════════════════
// WOO PRODUCTS MASTER TABLE + ATTRIBUTE TABLES
// ════════════════════════════════════════════════════════════════════════════

function ensure_woo_products_table(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS woo_products (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        woo_product_id  INT NOT NULL,
        name            VARCHAR(255) NOT NULL DEFAULT '',
        location        VARCHAR(255) NOT NULL DEFAULT '',
        address         TEXT NOT NULL DEFAULT '',
        course_type     VARCHAR(100) NOT NULL DEFAULT '',
        duration        VARCHAR(50)  NOT NULL DEFAULT '',
        synced_at       DATETIME DEFAULT NULL,
        UNIQUE KEY idx_woo_product_id (woo_product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function ensure_product_attributes_tables(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    // Per-product attribute store (one row per attribute per WC product)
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

    // Global registry of every attribute key that has ever appeared (drives variable dropdowns)
    $db->exec("CREATE TABLE IF NOT EXISTS `woo_attribute_registry` (
        `attr_key`      VARCHAR(100) NOT NULL PRIMARY KEY,
        `attr_label`    VARCHAR(255) NOT NULL DEFAULT '',
        `var_tag`       VARCHAR(150) NOT NULL DEFAULT '',
        `product_count` INT          NOT NULL DEFAULT 0,
        `last_seen_at`  DATETIME     DEFAULT NULL,
        `created_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Per-appointment snapshot copied from product attributes at order-sync time
    $db->exec("CREATE TABLE IF NOT EXISTS `appointment_attributes` (
        `id`             INT AUTO_INCREMENT PRIMARY KEY,
        `appointment_id` INT NOT NULL,
        `attr_key`       VARCHAR(100) NOT NULL,
        `attr_label`     VARCHAR(255) NOT NULL DEFAULT '',
        `attr_value`     TEXT NOT NULL DEFAULT '',
        UNIQUE KEY `uk_appt_key` (`appointment_id`, `attr_key`),
        INDEX `idx_appt` (`appointment_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Convert a WooCommerce attribute key to a {{Attr_XxxYyy}} template variable tag.
 * e.g. "pa_training-venue" → "{{Attr_TrainingVenue}}"
 *      "max_participants"  → "{{Attr_MaxParticipants}}"
 */
function woo_attr_key_to_var_tag(string $key): string
{
    $key = preg_replace('/^pa_/', '', $key);
    $key = str_replace(['-', '_', ' '], ' ', $key);
    return '{{Attr_' . str_replace(' ', '', ucwords(strtolower($key))) . '}}';
}

function sync_woo_products(array $products): array
{
    $db = getDB();
    ensure_woo_products_table($db);
    ensure_product_attributes_tables($db);

    $synced    = 0;
    $attrCount = 0;

    $stmt = $db->prepare("
        INSERT INTO woo_products (woo_product_id, name, location, address, course_type, duration, synced_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            name        = VALUES(name),
            location    = CASE WHEN location = '' THEN VALUES(location) ELSE location END,
            address     = CASE WHEN address  = '' THEN VALUES(address)  ELSE address  END,
            course_type = CASE WHEN course_type = '' THEN VALUES(course_type) ELSE course_type END,
            duration    = CASE WHEN duration = '' THEN VALUES(duration) ELSE duration END,
            synced_at   = NOW()
    ");

    $attrUpsert = $db->prepare("
        INSERT INTO woo_product_attributes (woo_product_id, attr_key, attr_label, attr_value)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE attr_label = VALUES(attr_label), attr_value = VALUES(attr_value),
                                updated_at = CURRENT_TIMESTAMP
    ");

    $regUpsert = $db->prepare("
        INSERT INTO woo_attribute_registry (attr_key, attr_label, var_tag, product_count, last_seen_at)
        VALUES (?, ?, ?, 1, NOW())
        ON DUPLICATE KEY UPDATE attr_label     = VALUES(attr_label),
                                var_tag        = VALUES(var_tag),
                                last_seen_at   = NOW()
    ");

    foreach ($products as $p) {
        $woo_id = (int)($p['woo_product_id'] ?? 0);
        if (!$woo_id || empty($p['name'])) continue;

        $stmt->execute([
            $woo_id,
            trim($p['name']),
            trim($p['location'] ?? ''),
            trim($p['address']  ?? ''),
            trim($p['course_type'] ?? ''),
            trim($p['duration'] ?? ''),
        ]);
        $synced++;

        // Sync custom attributes array: {"attr_key": {"label": "...", "value": "..."}}
        $attributes = $p['attributes'] ?? [];
        if (!is_array($attributes) || empty($attributes)) continue;

        foreach ($attributes as $rawKey => $attrData) {
            $attrKey   = strtolower(trim((string)$rawKey));
            if ($attrKey === '') continue;
            $attrLabel = trim((string)($attrData['label'] ?? $attrData['name'] ?? $rawKey));
            $attrValue = trim((string)($attrData['value'] ?? $attrData['values'] ?? ''));
            $varTag    = woo_attr_key_to_var_tag($attrKey);

            $attrUpsert->execute([$woo_id, $attrKey, $attrLabel, $attrValue]);
            $regUpsert->execute([$attrKey, $attrLabel, $varTag]);
            $attrCount++;
        }
    }

    // Refresh product_count for all registry entries after batch sync
    try {
        $db->exec("
            UPDATE woo_attribute_registry r
            SET product_count = (
                SELECT COUNT(DISTINCT woo_product_id)
                FROM   woo_product_attributes
                WHERE  attr_key = r.attr_key
            )
        ");
    } catch (Throwable $e) {}

    return [
        'success' => true,
        'message' => "Synced {$synced} products, {$attrCount} attributes.",
        'data'    => ['synced' => $synced, 'attributes' => $attrCount],
    ];
}

// ════════════════════════════════════════════════════════════════════════════
// CORE SYNC LOGIC
// ════════════════════════════════════════════════════════════════════════════

function sync_elementor_lead_data(array $l, bool $force = true): array
{
    $db = getDB();

    $email = strtolower(trim($l['email'] ?? ''));
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'No valid email provided.'];
    }

    // Ensure submission_id column exists (auto-migrate)
    static $has_sub_id_col = null;
    if ($has_sub_id_col === null) {
        $has_sub_id_col = has_col($db, 'leads', 'submission_id');
        if (!$has_sub_id_col) {
            try {
                $db->exec("ALTER TABLE leads ADD COLUMN submission_id VARCHAR(100) NULL DEFAULT NULL AFTER source");
                try { $db->exec("ALTER TABLE leads ADD INDEX idx_submission_id (submission_id)"); } catch (Exception $e) {}
                $has_sub_id_col = true;
            } catch (Exception $e) {
                error_log('[CRM] Could not add submission_id column: ' . $e->getMessage());
            }
        }
    }

    // Ensure preferred_name column exists (auto-migrate)
    if (!has_col($db, 'leads', 'preferred_name')) {
        try {
            $db->exec("ALTER TABLE leads ADD COLUMN preferred_name VARCHAR(255) NULL DEFAULT NULL AFTER last_name");
        } catch (Exception $e) {
            error_log('[CRM] Could not add preferred_name column: ' . $e->getMessage());
        }
    }

    $submission_id = trim($l['submission_id'] ?? '');

    $valid_genders = ['Male', 'Female', 'Other', 'Prefer not to say'];
    $gender     = in_array($l['gender'] ?? '', $valid_genders, true) ? $l['gender'] : null;
    $experience = trim($l['experience'] ?? '') ?: null;

    $desc_parts = [];
    if (!empty($l['form_name']))    $desc_parts[] = 'Form: '      . $l['form_name'];
    if (!empty($l['page_url']))     $desc_parts[] = 'Page URL: '  . $l['page_url'];
    if (!empty($l['submitted_at'])) $desc_parts[] = 'Submitted: ' . $l['submitted_at'];
    if (!empty($l['notes']))        $desc_parts[] = $l['notes'];
    $description = implode("\n", $desc_parts);

    try {
        $existing_lead = null;

        // Dedup by submission_id only — same email with a different submission = new lead
        if ($has_sub_id_col && $submission_id !== '') {
            $stmt = $db->prepare("SELECT id, status FROM leads WHERE submission_id = ? LIMIT 1");
            $stmt->execute([$submission_id]);
            $existing_lead = $stmt->fetch();
            if ($existing_lead && !$force) {
                return [
                    'success' => true,
                    'message' => 'Lead already synced from this submission, skipped.',
                    'data'    => ['skipped' => true, 'skipped_reason' => 'exists', 'lead_id' => (int) $existing_lead['id']],
                ];
            }
        }

        if ($existing_lead) {
            $sub_id_clause = ($has_sub_id_col && $submission_id !== '')
                ? ", submission_id = COALESCE(submission_id, NULLIF(CONVERT(? USING utf8mb4),''))"
                : '';
            $formNotes = trim($l['notes'] ?? '');
            $vals = [
                $l['first_name'] ?? '',
                $l['last_name'] ?? '',
                $l['phone'] ?? '',
                $l['address_line1'] ?? '',
                $l['city'] ?? '',
                $l['postcode'] ?? '',
                $gender,
                $l['qualification'] ?? '',
                $experience,
                $l['source'] ?? 'Elementor Form',
                $l['submitted_at'] ?? '',
                $formNotes,
                $l['preferred_name'] ?? '',
            ];
            if ($sub_id_clause !== '') $vals[] = $submission_id;
            $vals[] = (int) $existing_lead['id'];

            $db->prepare("
                UPDATE leads SET
                    first_name     = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), first_name),
                    last_name      = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), last_name),
                    phone          = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), phone),
                    address_line1  = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), address_line1),
                    city           = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), city),
                    postcode       = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), postcode),
                    gender         = COALESCE(CONVERT(? USING utf8mb4), gender),
                    qualification  = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), qualification),
                    experience     = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), experience),
                    source         = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), source),
                    lead_date      = COALESCE(lead_date, NULLIF(CONVERT(? USING utf8mb4),'')),
                    notes          = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), notes),
                    preferred_name = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), preferred_name)
                    {$sub_id_clause},
                    updated_at     = NOW()
                WHERE id = ?
            ")->execute($vals);
            $lead_id = (int) $existing_lead['id'];

        } else {
            $sub_col = $has_sub_id_col ? ', submission_id' : '';
            $sub_ph  = $has_sub_id_col ? ', CONVERT(? USING utf8mb4)' : '';
            $formNotes = trim($l['notes'] ?? '');
            $vals = [
                $l['first_name'] ?: 'Unknown',
                $l['last_name'] ?? '',
                $email,
                $l['phone'] ?? '',
                $l['address_line1'] ?? '',
                $l['city'] ?? '',
                $l['postcode'] ?? '',
                $gender,
                $l['qualification'] ?? '',
                $experience,
                $l['source'] ?? 'Elementor Form',
                $l['submitted_at'] ?? '',
                $formNotes,
                $l['preferred_name'] ?? '',
            ];
            if ($has_sub_id_col) $vals[] = $submission_id;

            $db->prepare("
                INSERT INTO leads
                    (first_name, last_name, email, phone,
                     address_line1, city, postcode,
                     gender, qualification, experience,
                     status, source, lead_date, notes, preferred_name{$sub_col})
                VALUES (
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    'new', CONVERT(? USING utf8mb4), COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), CURDATE()),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4){$sub_ph}
                )
            ")->execute($vals);
            $lead_id = (int) $db->lastInsertId();
        }

        $db->prepare("
            INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by)
            VALUES (?, NULL, 'Elementor Form Submission', ?, 'API Sync')
        ")->execute([$lead_id, $description ?: 'Lead captured from Elementor form.']);

        // Fire form-category email + SMS automation for newly created leads (status = 'new')
        if (!$existing_lead) {
            try {
                require_once __DIR__ . '/includes/email_trigger.php';
                triggerEmailsOnLeadStatusChange($db, $lead_id, 'new');
            } catch (Throwable $e) {
                error_log('[CRM Elementor Sync] email trigger failed for lead #' . $lead_id . ': ' . $e->getMessage());
            }
            try {
                require_once __DIR__ . '/includes/sms_trigger.php';
                triggerSmsOnLeadStatusChange($db, $lead_id, 'new');
            } catch (Throwable $e) {
                error_log('[CRM Elementor Sync] sms trigger failed for lead #' . $lead_id . ': ' . $e->getMessage());
            }
        }

        return ['success' => true, 'message' => 'Lead synced successfully.', 'data' => ['lead_id' => $lead_id]];

    } catch (PDOException $e) {
        error_log('[CRM Elementor Sync] PDO Error: ' . $e->getMessage() . ' | Payload: ' . json_encode($l));
        return ['success' => false, 'message' => 'Database error: ' . $e->getMessage()];
    }
}

function sync_order_data(array $o): array
{
    $db = getDB();

    $email = strtolower(trim($o['billing_email'] ?? ''));
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'skipped' => true, 'message' => 'No valid billing email.'];
    }

    $wc_status = strtolower(trim($o['status'] ?? 'processing'));
    $lead_status = map_lead_status($wc_status);

    // Prioritise appointment_status if provided, otherwise derive from order status
    $raw_appt_status = !empty($o['appointment_status']) ? $o['appointment_status'] : $wc_status;
    $appt_status = map_appt_status($raw_appt_status);

    try {
        // Auto-migrate: add woo_fee_details column if not present
        if (!has_col($db, 'appointments', 'woo_fee_details')) {
            try { $db->exec("ALTER TABLE appointments ADD COLUMN woo_fee_details TEXT DEFAULT NULL"); } catch (Exception $e) {}
        }

        // Ensure preferred_name column exists (auto-migrate)
        if (!has_col($db, 'leads', 'preferred_name')) {
            try {
                $db->exec("ALTER TABLE leads ADD COLUMN preferred_name VARCHAR(255) NULL DEFAULT NULL AFTER last_name");
            } catch (Exception $e) {
                error_log('[CRM] Could not add preferred_name column: ' . $e->getMessage());
            }
        }

        // ── Derive appointment variables first (needed for dedup lookup) ──
        $order_id  = (string) ($o['order_id'] ?? '');
        $course_id = resolve_course($db, $o['product_name'] ?? '', (int) ($o['course_id'] ?? 0));
        $appt_ref  = $o['appointment_ref'] ?? ('APT-WOO-' . $order_id);

        $pay_date   = !empty($o['payment_date']) ? $o['payment_date'] : date('Y-m-d H:i:s');
        $amount     = (float) ($o['total'] ?? 0);
        $pay_ref    = $o['transaction_id'] ?? '';
        $pay_method = $o['payment_method'] ?? 'Card';

        if (!empty($o['start'])) {
            try {
                $start_dt  = new DateTime($o['start']);
                $appt_date = $start_dt->format('Y-m-d');
                $appt_time = $start_dt->format('H:i:s');
            } catch (Exception $e) {
                $appt_date = $o['appointment_date'] ?? null;
                $appt_time = !empty($o['appointment_time']) ? $o['appointment_time'] : null;
            }
        } else {
            $appt_date = $o['appointment_date'] ?? null;
            $appt_time = !empty($o['appointment_time']) ? $o['appointment_time'] : null;
        }

        $course_type       = !empty($o['course_type'])       ? $o['course_type']       : '';
        $duration          = !empty($o['duration'])          ? $o['duration']          : '1 day';
        $training_location = !empty($o['location_name'])     ? $o['location_name']     : '';
        $training_address  = !empty($o['location_address'])  ? $o['location_address']  : '';
        $woo_product_name  = !empty($o['product_name'])      ? $o['product_name']      : '';
        $fee_details_note  = !empty($o['fee_details_note'])  ? $o['fee_details_note']  : '';

        // ── Effective shipping address ────────────────────────────────────
        // WooCommerce returns empty strings when the customer selects
        // "Ship to same address as billing". In that case we use billing so
        // the CRM always has a real address to print/display on the shipping page.
        $eff_ship_fname   = !empty($o['shipping_first_name']) ? $o['shipping_first_name'] : ($o['billing_first_name'] ?? '');
        $eff_ship_lname   = !empty($o['shipping_last_name'])  ? $o['shipping_last_name']  : ($o['billing_last_name']  ?? '');
        $eff_ship_addr1   = !empty($o['shipping_address_1'])  ? $o['shipping_address_1']  : ($o['billing_address_1']  ?? '');
        $eff_ship_addr2   = !empty($o['shipping_address_2'])  ? $o['shipping_address_2']  : ($o['billing_address_2']  ?? '');
        $eff_ship_city    = !empty($o['shipping_city'])       ? $o['shipping_city']       : ($o['billing_city']       ?? '');
        $eff_ship_state   = !empty($o['shipping_state'])      ? $o['shipping_state']      : ($o['billing_state']      ?? '');
        $eff_ship_postcode= !empty($o['shipping_postcode'])   ? $o['shipping_postcode']   : ($o['billing_postcode']   ?? '');
        $eff_ship_country = !empty($o['shipping_country'])    ? $o['shipping_country']    : ($o['billing_country']    ?? '');
        $eff_ship_phone   = !empty($o['shipping_phone'])      ? $o['shipping_phone']      : ($o['billing_phone']      ?? '');

        // ── Dedup by order ID: look for existing appointment first ────────
        // Same order ID = same lead; different order ID = new lead regardless of email
        $stmt = $db->prepare("
            SELECT id, lead_id FROM appointments
            WHERE appointment_ref = CONVERT(? USING utf8mb4)
               OR (woo_order_id = CONVERT(? USING utf8mb4) AND appointment_ref LIKE 'APT-WOO-%')
            ORDER BY (appointment_ref = CONVERT(? USING utf8mb4)) DESC
            LIMIT 1
        ");
        $stmt->execute([$appt_ref, $order_id, $appt_ref]);
        $existing_appt = $stmt->fetch();

        // ── Upsert Lead ──────────────────────────────────────────────────
        if ($existing_appt) {
            // This order already has a lead — update it
            $lead_id = (int) $existing_appt['lead_id'];
            $existing_lead = $db->prepare("SELECT id, status FROM leads WHERE id = ? LIMIT 1");
            $existing_lead->execute([$lead_id]);
            $existing_lead = $existing_lead->fetch();

            if ($existing_lead) {
                $priority = ['completed' => 5, 'enrolled' => 4, 'refunded' => 3, 'cancelled' => 2, 'contacted' => 1, 'new' => 0];
                $best_status = ($priority[$lead_status] ?? 0) >= ($priority[$existing_lead['status']] ?? 0)
                    ? $lead_status : $existing_lead['status'];

                $db->prepare("
                    UPDATE leads SET
                        first_name              = CONVERT(? USING utf8mb4),
                        last_name               = CONVERT(? USING utf8mb4),
                        phone                   = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), phone),
                        address_line1           = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), address_line1),
                        address_line2           = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), address_line2),
                        city                    = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), city),
                        county                  = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), county),
                        postcode                = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), postcode),
                        gender                  = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), gender),
                        qualification           = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), qualification),
                        experience              = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), experience),
                        preferred_name          = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), preferred_name),
                        source                  = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), source),
                        device_type             = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), device_type),
                        shipping_address_line1  = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_address_line1),
                        shipping_address_line2  = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_address_line2),
                        shipping_city           = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_city),
                        shipping_county         = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_county),
                        shipping_postcode       = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_postcode),
                        shipping_country        = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_country),
                        shipping_phone          = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_phone),
                        status                  = ?,
                        lead_date               = COALESCE(lead_date, NULLIF(CONVERT(? USING utf8mb4),'')),
                        updated_at              = NOW()
                    WHERE id = ?
                ")->execute([
                    $o['billing_first_name'] ?? 'Unknown',
                    $o['billing_last_name'] ?? 'Customer',
                    $o['billing_phone'] ?? '',
                    $o['billing_address_1'] ?? '',
                    $o['billing_address_2'] ?? '',
                    $o['billing_city'] ?? '',
                    $o['billing_state'] ?? '',
                    $o['billing_postcode'] ?? '',
                    $o['gender'] ?? '',
                    $o['qualification'] ?? '',
                    $o['experience'] ?? '',
                    $o['preferred_name'] ?? '',
                    $o['source'] ?? 'Direct',
                    $o['device_type'] ?? '',
                    $eff_ship_addr1,
                    $eff_ship_addr2,
                    $eff_ship_city,
                    $eff_ship_state,
                    $eff_ship_postcode,
                    $eff_ship_country,
                    $eff_ship_phone,
                    $best_status,
                    $o['date_created'] ?? '',
                    $lead_id,
                ]);
            }
        } else {
            // New order — always create a new lead (no email merge)
            $db->prepare("
                INSERT INTO leads
                    (first_name, last_name, email, phone, gender,
                     address_line1, address_line2, city, county, postcode, country,
                     qualification, experience, status, source, device_type, preferred_name, lead_date,
                     shipping_address_line1, shipping_address_line2, shipping_city,
                     shipping_county, shipping_postcode, shipping_country, shipping_phone)
                VALUES (
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    ?, CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4),
                    COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), CURDATE()),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4), CONVERT(? USING utf8mb4),
                    CONVERT(? USING utf8mb4)
                )
            ")->execute([
                $o['billing_first_name'] ?? 'Unknown',
                $o['billing_last_name'] ?? 'Customer',
                $email,
                $o['billing_phone'] ?? '',
                $o['gender'] ?? '',
                $o['billing_address_1'] ?? '',
                $o['billing_address_2'] ?? '',
                $o['billing_city'] ?? '',
                $o['billing_state'] ?? '',
                $o['billing_postcode'] ?? '',
                $o['billing_country'] ?? 'GB',
                $o['qualification'] ?? '',
                $o['experience'] ?? '',
                $lead_status,
                $o['source'] ?? 'Direct',
                $o['device_type'] ?? '',
                $o['preferred_name'] ?? '',
                $o['date_created'] ?? '',
                $eff_ship_addr1,
                $eff_ship_addr2,
                $eff_ship_city,
                $eff_ship_state,
                $eff_ship_postcode,
                $eff_ship_country,
                $eff_ship_phone,
            ]);
            $lead_id = (int) $db->lastInsertId();
        }

        // ── Upsert Appointment ───────────────────────────────────────────

        if ($existing_appt) {
            // Build dynamic UPDATE based on which columns exist
            $sets = [
                "status = ?",
                "amount_paid = ?",
                "payment_method = CONVERT(? USING utf8mb4)",
                "payment_ref = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), payment_ref)",
                "payment_date = ?",
                "appointment_date = COALESCE(?, appointment_date)",
                "updated_at = NOW()"
            ];
            $vals = [$appt_status, $amount, $pay_method, $pay_ref, $pay_date, $appt_date];

            if (has_woo_status_col($db)) {
                array_splice($sets, 1, 0, ["woo_order_status = CONVERT(? USING utf8mb4)"]);
                array_splice($vals, 1, 0, [$wc_status]);
            }
            if (has_col($db, 'appointments', 'appointment_time') && $appt_time) {
                $sets[] = "appointment_time = ?";
                $vals[] = $appt_time;
            }
            if (has_col($db, 'appointments', 'course_type') && $course_type) {
                $sets[] = "course_type = CONVERT(? USING utf8mb4)";
                $vals[] = $course_type;
            }
            if (has_col($db, 'appointments', 'training_location') && $training_location) {
                $sets[] = "training_location = CONVERT(? USING utf8mb4)";
                $vals[] = $training_location;
            }
            if (has_col($db, 'appointments', 'training_address') && $training_address) {
                $sets[] = "training_address = CONVERT(? USING utf8mb4)";
                $vals[] = $training_address;
            }
            if (has_col($db, 'appointments', 'woo_product_name') && $woo_product_name) {
                $sets[] = "woo_product_name = CONVERT(? USING utf8mb4)";
                $vals[] = $woo_product_name;
            }
            if (has_col($db, 'appointments', 'woo_fee_details') && $fee_details_note) {
                $sets[] = "woo_fee_details = CONVERT(? USING utf8mb4)";
                $vals[] = $fee_details_note;
            }
            if (has_col($db, 'appointments', 'shipping_first_name')) {
                // Use COALESCE(NULLIF(...), existing) so a blank incoming value
                // (e.g. WC "ship to same address") never wipes a stored shipping address.
                array_push($sets,
                    "shipping_first_name    = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_first_name)",
                    "shipping_last_name     = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_last_name)",
                    "shipping_address_line1 = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_address_line1)",
                    "shipping_address_line2 = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_address_line2)",
                    "shipping_city          = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_city)",
                    "shipping_county        = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_county)",
                    "shipping_postcode      = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_postcode)",
                    "shipping_country       = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_country)",
                    "shipping_phone         = COALESCE(NULLIF(CONVERT(? USING utf8mb4),''), shipping_phone)"
                );
                array_push($vals,
                    $eff_ship_fname,
                    $eff_ship_lname,
                    $eff_ship_addr1,
                    $eff_ship_addr2,
                    $eff_ship_city,
                    $eff_ship_state,
                    $eff_ship_postcode,
                    $eff_ship_country,
                    $eff_ship_phone
                );
            }
            $vals[] = $existing_appt['id'];
            $db->prepare("UPDATE appointments SET " . implode(', ', $sets) . " WHERE id = ?")
                ->execute($vals);
            $appt_id = (int) $existing_appt['id'];
        } else {
            // Build dynamic INSERT based on which columns exist
            $cols = [
                'appointment_ref',
                'lead_id',
                'course_id',
                'woo_order_id',
                'order_ref',
                'appointment_date',
                'duration',
                'amount_paid',
                'transaction_fee',
                'payment_method',
                'payment_ref',
                'payment_date',
                'status',
                'notes'
            ];
            $phs = [
                'CONVERT(? USING utf8mb4)',
                '?',
                '?',
                'CONVERT(? USING utf8mb4)',
                'CONVERT(? USING utf8mb4)',
                '?',
                '?',
                '?',
                '0',
                'CONVERT(? USING utf8mb4)',
                'CONVERT(? USING utf8mb4)',
                '?',
                '?',
                'CONVERT(? USING utf8mb4)'
            ];
            $vals = [
                $appt_ref,
                $lead_id,
                $course_id,
                $order_id,
                'ORD-' . $order_id,
                $appt_date,
                $duration,
                $amount,
                $pay_method,
                $pay_ref,
                $pay_date,
                $appt_status,
                'Synced via API from WooCommerce [' . (!empty($o['appointment_status']) ? 'APPOINTMENT' : 'ORDER') . ' #' . $order_id . ']',
            ];

            if (has_woo_status_col($db)) {
                // Insert before notes
                array_splice($cols, -1, 0, ['woo_order_status']);
                array_splice($phs, -1, 0, ['CONVERT(? USING utf8mb4)']);
                array_splice($vals, -1, 0, [$wc_status]);
            }
            if (has_col($db, 'appointments', 'appointment_time')) {
                array_splice($cols, 5, 0, ['appointment_time']);
                array_splice($phs, 5, 0, ['?']);
                array_splice($vals, 5, 0, [$appt_time]);
            }
            if (has_col($db, 'appointments', 'course_type') && $course_type) {
                array_splice($cols, -1, 0, ['course_type']);
                array_splice($phs, -1, 0, ['CONVERT(? USING utf8mb4)']);
                array_splice($vals, -1, 0, [$course_type]);
            }
            if (has_col($db, 'appointments', 'training_location') && $training_location) {
                array_splice($cols, -1, 0, ['training_location']);
                array_splice($phs, -1, 0, ['CONVERT(? USING utf8mb4)']);
                array_splice($vals, -1, 0, [$training_location]);
            }
            if (has_col($db, 'appointments', 'training_address') && $training_address) {
                array_splice($cols, -1, 0, ['training_address']);
                array_splice($phs, -1, 0, ['CONVERT(? USING utf8mb4)']);
                array_splice($vals, -1, 0, [$training_address]);
            }
            if (has_col($db, 'appointments', 'woo_product_name') && $woo_product_name) {
                array_splice($cols, -1, 0, ['woo_product_name']);
                array_splice($phs, -1, 0, ['CONVERT(? USING utf8mb4)']);
                array_splice($vals, -1, 0, [$woo_product_name]);
            }
            if (has_col($db, 'appointments', 'woo_fee_details') && $fee_details_note) {
                array_splice($cols, -1, 0, ['woo_fee_details']);
                array_splice($phs, -1, 0, ['CONVERT(? USING utf8mb4)']);
                array_splice($vals, -1, 0, [$fee_details_note]);
            }
            if (has_col($db, 'appointments', 'shipping_first_name')) {
                $shippingColsArr = [
                    'shipping_first_name', 'shipping_last_name', 
                    'shipping_address_line1', 'shipping_address_line2', 
                    'shipping_city', 'shipping_county', 
                    'shipping_postcode', 'shipping_country', 'shipping_phone'
                ];
                $shippingPhsArr = array_fill(0, 9, 'CONVERT(? USING utf8mb4)');
                $shippingValsArr = [
                    $eff_ship_fname,
                    $eff_ship_lname,
                    $eff_ship_addr1,
                    $eff_ship_addr2,
                    $eff_ship_city,
                    $eff_ship_state,
                    $eff_ship_postcode,
                    $eff_ship_country,
                    $eff_ship_phone,
                ];
                array_splice($cols, -1, 0, $shippingColsArr);
                array_splice($phs, -1, 0, $shippingPhsArr);
                array_splice($vals, -1, 0, $shippingValsArr);
            }

            $db->prepare("INSERT INTO appointments (" . implode(',', $cols) . ") VALUES (" . implode(',', $phs) . ")")
                ->execute($vals);
            $appt_id = (int) $db->lastInsertId();
        }

        // ── Copy product attributes → appointment_attributes ─────────────
        // Lets email/SMS templates use {{Attr_XxxYyy}} variables for any
        // attribute synced against the WooCommerce product.
        try {
            ensure_product_attributes_tables($db);
            $woo_pid = (int)($o['woo_product_id'] ?? 0);
            if (!$woo_pid && $woo_product_name !== '') {
                // Fall back to name-based lookup
                $pLookup = $db->prepare("SELECT woo_product_id FROM woo_products WHERE name = ? LIMIT 1");
                $pLookup->execute([trim($woo_product_name)]);
                $woo_pid = (int)($pLookup->fetchColumn() ?: 0);
            }
            if ($woo_pid) {
                $srcAttrs = $db->prepare(
                    "SELECT attr_key, attr_label, attr_value FROM woo_product_attributes WHERE woo_product_id = ?"
                );
                $srcAttrs->execute([$woo_pid]);
                $apptAttrUpsert = $db->prepare("
                    INSERT INTO appointment_attributes (appointment_id, attr_key, attr_label, attr_value)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE attr_label = VALUES(attr_label), attr_value = VALUES(attr_value)
                ");
                foreach ($srcAttrs->fetchAll(PDO::FETCH_ASSOC) as $attr) {
                    $apptAttrUpsert->execute([$appt_id, $attr['attr_key'], $attr['attr_label'], $attr['attr_value']]);
                }
            }
        } catch (Throwable $e) {
            error_log('[api] appointment_attributes copy failed for appt #' . $appt_id . ': ' . $e->getMessage());
        }

        // ── Activity log ─────────────────────────────────────────────────
        $db->prepare("
            INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by)
            VALUES (?,?,?,?,'API Sync')
        ")->execute([
                    $lead_id,
                    $appt_id,
                    'Sync Update',
                    'Order #' . $order_id . ' [' . strtoupper($wc_status) . '] synced — Appt Status: ' . strtoupper($appt_status)
                ]);

        // ── Fire email + SMS automation for the appointment status ────────
        // Runs on new appointments and on status changes (e.g. processing → confirmed).
        // Same condition model drives both channels.
        try {
            require_once __DIR__ . '/includes/email_trigger.php';
            triggerEmailsOnStatusChange($db, $appt_id, $appt_status);
        } catch (Throwable $e) {
            error_log('[api] email trigger failed for appt #' . $appt_id . ': ' . $e->getMessage());
        }
        try {
            require_once __DIR__ . '/includes/sms_trigger.php';
            triggerSmsOnStatusChange($db, $appt_id, $appt_status);
        } catch (Throwable $e) {
            error_log('[api] sms trigger failed for appt #' . $appt_id . ': ' . $e->getMessage());
        }

        return [
            'success' => true,
            'message' => "Order #{$order_id} → Lead #{$lead_id}, Appointment #{$appt_id}",
            'data' => ['lead_id' => $lead_id, 'appt_id' => $appt_id],
        ];

    } catch (PDOException $e) {
        return ['success' => false, 'message' => 'DB error: ' . $e->getMessage()];
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────

function map_lead_status(string $s): string
{
    return [
        'processing' => 'enrolled',
        'completed' => 'enrolled',
        'cancelled' => 'closed',
        'refunded' => 'refunded',
        'failed' => 'new',
        'on-hold' => 'new',
        'pending' => 'new'
    ][$s] ?? 'new';
}

function map_appt_status(string $s): string
{
    $map = [
        // Order statuses — processing means payment received & lead enrolled → confirmed
        'processing' => 'confirmed',
        'completed' => 'confirmed',
        'cancelled' => 'cancelled',
        'refunded' => 'refunded',
        'failed' => 'cancelled',
        'on-hold' => 'pending',
        'pending' => 'pending',

        // Appointment statuses (from plugin)
        'scheduled' => 'confirmed',
        'confirmed' => 'confirmed',
        'complete' => 'attended',
        'closed' => 'cancelled',
        'was-not-needed' => 'cancelled',
    ];
    return $map[$s] ?? 'pending';
}

function resolve_course(PDO $db, string $product_name, int $hint_id): int
{
    if ($hint_id > 0) {
        $r = $db->prepare("SELECT id FROM courses WHERE id=? AND is_active=1");
        $r->execute([$hint_id]);
        if ($r->fetch())
            return $hint_id;
    }
    foreach (explode(' ', strtolower($product_name)) as $word) {
        if (strlen($word) > 4) {
            $r = $db->prepare("SELECT id FROM courses WHERE LOWER(name) LIKE ? AND is_active=1 LIMIT 1");
            $r->execute(['%' . $word . '%']);
            $row = $r->fetch();
            if ($row)
                return (int) $row['id'];
        }
    }
    return (int) (get_option_direct('earwax_crm_default_course_id') ?: 1);
}

function has_col(PDO $db, string $table, string $col): bool
{
    static $cache = [];
    $key = $table . '.' . $col;
    if (isset($cache[$key]))
        return $cache[$key];
    try {
        $cache[$key] = $db->query("SHOW COLUMNS FROM {$table} LIKE '{$col}'")->rowCount() > 0;
    } catch (Exception $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function has_woo_status_col(PDO $db): bool
{
    static $v = null;
    if ($v !== null)
        return $v;
    try {
        $v = $db->query("SHOW COLUMNS FROM appointments LIKE 'woo_order_status'")->rowCount() > 0;
    } catch (Exception $e) {
        $v = false;
    }
    return $v;
}

function get_option_direct(string $key): string
{
    $cfg_file = __DIR__ . '/.crm_api_config.php';
    if (file_exists($cfg_file)) {
        $cfg = include $cfg_file;
        return (string) ($cfg[$key] ?? '');
    }
    return '';
}

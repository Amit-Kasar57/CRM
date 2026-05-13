<?php
/**
 * Admin WooCommerce read handler: woo_products
 */

function admin_woo_products(array $user): void
{
    $db = getDB();

    try {
        $products = $db->query("SELECT * FROM woo_products ORDER BY name ASC")->fetchAll();
        $lastSync = $db->query("SELECT MAX(synced_at) FROM woo_products")->fetchColumn();
    } catch (Throwable $e) {
        respond(false, 'WooCommerce products table not found.', [], 500, 'ERR_DB');
    }

    // Build attribute map
    $attrMap = [];
    try {
        foreach ($db->query("SELECT woo_product_id, attr_label, attr_value FROM woo_product_attributes ORDER BY attr_key") as $ar) {
            $attrMap[(int)$ar['woo_product_id']][] = $ar;
        }
    } catch (Throwable $e) {}

    respond(true, 'OK', [
        'products'  => $products,
        'total'     => count($products),
        'last_sync' => $lastSync ?: null,
        'attr_map'  => $attrMap,
    ]);
}

// ── Mutations ─────────────────────────────────────────────────────────────────

function admin_woo_sync(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();

    // Trigger sync via the existing WP API endpoint (api.php) if configured
    $cfgFile = __DIR__ . '/../../.crm_api_config.php';
    $cfg     = file_exists($cfgFile) ? (include $cfgFile) : [];
    $apiKey  = $cfg['crm_api_key'] ?? '';

    if (!$apiKey) {
        respond(false, 'WooCommerce API key not configured. Generate one in Settings → API.', [], 500, 'ERR_SERVER');
    }

    // The sync is triggered by the WordPress plugin calling api.php.
    // From the CRM side we can only return a prompt for the WP plugin to re-sync.
    // Return current product count so the UI can display something meaningful.
    try {
        $products = $db->query("SELECT id, name, location, course_type, synced_at FROM woo_products ORDER BY name ASC")->fetchAll();
        respond(true, 'Sync request acknowledged. The WordPress plugin will push updated products on next cron run.', [
            'synced'   => count($products),
            'products' => $products,
        ]);
    } catch (Throwable $e) {
        respond(false, 'WooCommerce table not found.', [], 500, 'ERR_DB');
    }
}

<?php
/**
 * WooProductsService.php
 * Handles backend logic for WooCommerce product master list management.
 */

/**
 * Ensures required tables for WooProducts exist.
 * @return void
 */
function ensureWooProductsTables(): void
{
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS woo_products (
        id             INT AUTO_INCREMENT PRIMARY KEY,
        woo_product_id  INT NOT NULL,
        name            VARCHAR(255) NOT NULL DEFAULT '',
        location        VARCHAR(255) NOT NULL DEFAULT '',
        address         TEXT NOT NULL DEFAULT '',
        course_type     VARCHAR(100) NOT NULL DEFAULT '',
        duration        VARCHAR(50)  NOT NULL DEFAULT '',
        synced_at       DATETIME DEFAULT NULL,
        UNIQUE KEY idx_woo_product_id (woo_product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS `woo_product_attributes` (
        `id`             INT AUTO_INCREMENT PRIMARY KEY,
        `woo_product_id` INT NOT NULL,
        `attr_key`       VARCHAR(100) NOT NULL,
        `attr_label`     VARCHAR(255) NOT NULL DEFAULT '',
        `attr_value`     TEXT NOT NULL DEFAULT '',
        `updated_at`     DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_prod_key` (`woo_product_id`, `attr_key`),
        INDEX `idx_attr_key` (`attr_key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `woo_attribute_registry` (
        `attr_key`      VARCHAR(100) NOT NULL PRIMARY KEY,
        `attr_label`    VARCHAR(255) NOT NULL DEFAULT '',
        `var_tag`       VARCHAR(150) NOT NULL DEFAULT '',
        `product_count` INT          NOT NULL DEFAULT 0,
        `last_seen_at`  DATETIME     DEFAULT NULL,
        `created_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Handles product creation and updates.
 * @return void
 */
function handleWooProductActions(): void
{
    $db = getDB();
    $_currentUser = currentUser();
    if (($_currentUser['role'] ?? '') !== 'admin') return;

    if (isset($_POST['save_product'])) {
        $pid = (int)$_POST['product_id'];
        if ($pid > 0) {
            $db->prepare("UPDATE woo_products SET name=?, location=?, address=?, course_type=?, duration=? WHERE id=?")
               ->execute([
                   trim($_POST['name'] ?? ''),
                   trim($_POST['location'] ?? ''),
                   trim($_POST['address'] ?? ''),
                   trim($_POST['course_type'] ?? ''),
                   trim($_POST['duration'] ?? ''),
                   $pid,
               ]);

            $attrEdits = $_POST['attr'] ?? [];
            if (is_array($attrEdits) && !empty($attrEdits)) {
                $wooLookup = $db->prepare("SELECT woo_product_id FROM woo_products WHERE id=? LIMIT 1");
                $wooLookup->execute([$pid]);
                $wooId = (int)($wooLookup->fetchColumn() ?: 0);
                if ($wooId) {
                    $attrSave = $db->prepare("UPDATE woo_product_attributes SET attr_value=? WHERE woo_product_id=? AND attr_key=?");
                    foreach ($attrEdits as $attrKey => $attrVal) {
                        $attrKey = preg_replace('/[^a-z0-9_\-]/', '', strtolower($attrKey));
                        if ($attrKey) $attrSave->execute([trim($attrVal), $wooId, $attrKey]);
                    }
                }
            }
            setFlash('success', 'Product updated successfully.');
        }
        header('Location: woo_products.php');
        exit;
    }

    if (isset($_POST['delete_product'])) {
        $pid = (int)$_POST['product_id'];
        if ($pid > 0) {
            $db->prepare("DELETE FROM woo_products WHERE id=?")->execute([$pid]);
            setFlash('success', 'Product removed from master list.');
        }
        header('Location: woo_products.php');
        exit;
    }

    if (isset($_POST['add_product'])) {
        $name = trim($_POST['name'] ?? '');
        if ($name) {
            $db->prepare("INSERT INTO woo_products (woo_product_id, name, location, address, course_type, duration, synced_at)
                          VALUES (0, ?, ?, ?, ?, ?, NOW())")
               ->execute([
                   $name,
                   trim($_POST['location'] ?? ''),
                   trim($_POST['address'] ?? ''),
                   trim($_POST['course_type'] ?? ''),
                   trim($_POST['duration'] ?? ''),
               ]);
            setFlash('success', 'Product added to master list.');
        }
        header('Location: woo_products.php');
        exit;
    }
}

/**
 * Fetches all woo products and related metadata.
 * @return array
 */
function getWooProductsData(): array
{
    $db = getDB();
    
    $products = $db->query("SELECT * FROM woo_products ORDER BY name ASC")->fetchAll();
    $lastSync = $db->query("SELECT MAX(synced_at) FROM woo_products")->fetchColumn();
    $totalAttrKeys = (int)$db->query("SELECT COUNT(*) FROM woo_attribute_registry")->fetchColumn();

    // Build attribute map
    $attrMap = [];
    try {
        foreach ($db->query("SELECT woo_product_id, attr_label, attr_value FROM woo_product_attributes ORDER BY attr_key") as $ar) {
            $attrMap[(int)$ar['woo_product_id']][] = $ar;
        }
    } catch (Throwable $e) {}

    $attrRegistry = [];
    try {
        $attrRegistry = $db->query(
            "SELECT attr_key, attr_label, var_tag, product_count FROM woo_attribute_registry ORDER BY attr_label"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}

    return [
        'products'      => $products,
        'total'         => count($products),
        'lastSync'      => $lastSync,
        'totalAttrKeys' => $totalAttrKeys,
        'attrMap'       => $attrMap,
        'attrRegistry'  => $attrRegistry
    ];
}

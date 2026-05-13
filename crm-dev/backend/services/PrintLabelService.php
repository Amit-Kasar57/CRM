<?php
/**
 * PrintLabelService.php
 * Handles backend logic for fetching shipping label data.
 */

/**
 * Fetches data for printing shipping labels.
 * @return array
 */
function getLabelData(): array
{
    $db = getDB();
    $printType = trim($_POST['print_type'] ?? 'standard');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (empty($_POST['appt_ids']) && $printType !== 'company')) {
        return ['error' => "No orders selected for printing."];
    }

    $appt_ids = !empty($_POST['appt_ids']) ? array_map('intval', $_POST['appt_ids']) : [];
    $labels = [];

    if (!empty($appt_ids)) {
        $placeholders = str_repeat('?,', count($appt_ids) - 1) . '?';

        // Fetch Orders
        $sql = "
            SELECT
                a.woo_order_id, a.id, a.woo_product_name,
                a.shipping_first_name, a.shipping_last_name,
                a.shipping_address_line1 AS appt_ship_addr1, a.shipping_address_line2 AS appt_ship_addr2,
                a.shipping_city AS appt_ship_city, a.shipping_county AS appt_ship_county,
                a.shipping_postcode AS appt_ship_postcode, a.shipping_country AS appt_ship_country,
                a.shipping_phone AS appt_ship_phone,
                l.first_name, l.last_name,
                l.shipping_address_line1, l.shipping_address_line2, l.shipping_city,
                l.shipping_county, l.shipping_postcode, l.shipping_country,
                l.shipping_phone, l.phone,
                l.address_line1, l.city, l.postcode,
                c.name AS course_name
            FROM appointments a
            JOIN leads l ON l.id = a.lead_id
            LEFT JOIN courses c ON c.id = a.course_id
            WHERE a.id IN ($placeholders)
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($appt_ids);
        $labels = $stmt->fetchAll();

        if (empty($labels)) {
            return ['error' => "Selected orders could not be found."];
        }
    }

    return ['labels' => $labels, 'printType' => $printType];
}

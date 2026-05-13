<?php
/**
 * ShippingService.php
 * Handles backend logic for shipping management.
 */

/**
 * Handles shipping status update.
 * @return void
 */
function handleShippingStatusUpdate(): void
{
    $db = getDB();
    $appt_id = (int)($_POST['appt_id'] ?? 0);
    $newStatus = trim($_POST['status'] ?? '');
    $allowed = ['pending', 'processing', 'shipped', 'delivered', 'returned'];

    if ($appt_id && in_array($newStatus, $allowed)) {
        $dateSet = '';
        $params = [$newStatus, $appt_id];
        
        if (in_array($newStatus, ['shipped', 'delivered'])) {
            $dateSet = ", shipping_date = COALESCE(shipping_date, CURDATE())";
        }

        $db->prepare("UPDATE appointments SET shipping_status=?, updated_at=NOW() $dateSet WHERE id=?")
           ->execute($params);

        $row = $db->query("SELECT lead_id FROM appointments WHERE id=$appt_id")->fetch();
        if ($row) {
            logActivity($row['lead_id'], $appt_id, 'Shipping Updated', 'Shipping status changed to: ' . ucfirst($newStatus));
        }

        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
            exit;
        }
    }
}

/**
 * Handles shipping address update.
 * @return void
 */
function handleShippingAddressUpdate(): void
{
    $db = getDB();
    $appt_id = (int)($_POST['appt_id'] ?? 0);
    if ($appt_id) {
        $db->prepare("
            UPDATE appointments SET
                shipping_first_name    = ?,
                shipping_last_name     = ?,
                shipping_address_line1 = ?,
                shipping_address_line2 = ?,
                shipping_city          = ?,
                shipping_county        = ?,
                shipping_postcode      = ?,
                shipping_country       = ?,
                shipping_phone         = ?,
                updated_at             = NOW()
            WHERE id = ?
        ")->execute([
            trim($_POST['ship_first_name']  ?? ''),
            trim($_POST['ship_last_name']   ?? ''),
            trim($_POST['ship_addr1']       ?? ''),
            trim($_POST['ship_addr2']       ?? ''),
            trim($_POST['ship_city']        ?? ''),
            trim($_POST['ship_county']      ?? ''),
            trim($_POST['ship_postcode']    ?? ''),
            trim($_POST['ship_country']     ?? ''),
            trim($_POST['ship_phone']       ?? ''),
            $appt_id,
        ]);
        $r = $db->prepare("SELECT lead_id FROM appointments WHERE id=?");
        $r->execute([$appt_id]);
        $r = $r->fetch();
        if ($r) logActivity($r['lead_id'], $appt_id, 'Shipping Address Updated', 'Shipping address manually updated from shipping page');
    }
    header('Content-Type: application/json');
    echo json_encode(['success' => true]);
    exit;
}

/**
 * Handles archiving or deleting an appointment.
 * @return void
 */
function handleAppointmentAction(): void
{
    $db = getDB();
    $_currentUser = currentUser();
    if (($_currentUser['role'] ?? '') !== 'admin') return;

    $appt_id = (int)($_POST['appt_id'] ?? 0);
    if ($appt_id) {
        $r = $db->prepare("SELECT lead_id FROM appointments WHERE id=?");
        $r->execute([$appt_id]);
        $r = $r->fetch();
        
        if (isset($_POST['delete_appointment'])) {
            if ($r) logActivity($r['lead_id'], $appt_id, 'Order Deleted', 'Order deleted from shipping view');
            $db->prepare("DELETE FROM appointments WHERE id=?")->execute([$appt_id]);
        } else {
            $archived = 1;
            $db->prepare("UPDATE appointments SET archived=?, updated_at=NOW() WHERE id=?")->execute([$archived, $appt_id]);
            if ($r) {
                logActivity($r['lead_id'], $appt_id, 'Order Archived', 'Order archived from shipping view');
            }
        }
    }
    header('Location: shipping.php');
    exit;
}

/**
 * Fetches the shipping list.
 * @param string $statusFilter
 * @param string $search
 * @return array
 */
function getShippingList(string $statusFilter, string $search): array
{
    $db = getDB();
    $where = [];
    $params = [];

    $where[] = "(a.course_type LIKE '%Training + Equipment%' OR c.name LIKE '%Training + Equipment%' OR a.woo_product_name LIKE '%Training + Equipment%')";
    $where[] = "a.status NOT IN ('cancelled', 'refunded')";
    $where[] = "(a.archived IS NULL OR a.archived = 0)";

    if ($statusFilter !== '') {
        $where[] = 'a.shipping_status = ?';
        $params[] = $statusFilter;
    }

    if ($search) {
        $where[] = "(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.shipping_address_line1 LIKE ? OR a.woo_order_id LIKE ?)";
        $s = "%$search%";
        array_push($params, $s, $s, $s, $s, $s);
    }

    $whereSQL = implode(' AND ', $where);

    $sql = "
        SELECT 
            a.id, a.woo_order_id, a.created_at AS order_date, 
            a.shipping_status, a.shipping_date, COALESCE(a.archived, 0) AS archived,
            a.shipping_first_name, a.shipping_last_name,
            a.shipping_address_line1 AS appt_ship_addr1, a.shipping_address_line2 AS appt_ship_addr2, 
            a.shipping_city AS appt_ship_city, a.shipping_county AS appt_ship_county, 
            a.shipping_postcode AS appt_ship_postcode, a.shipping_country AS appt_ship_country,
            a.shipping_phone AS appt_ship_phone,
            l.id AS lead_id, l.first_name, l.last_name, 
            l.shipping_address_line1, l.shipping_address_line2, l.shipping_city, 
            l.shipping_county, l.shipping_postcode, l.shipping_country,
            l.shipping_phone, l.phone,
            l.address_line1, l.address_line2 AS billing_addr2, l.city AS billing_city,
            l.county AS billing_county, l.postcode AS billing_postcode, l.country AS billing_country,
            c.name AS course_name, a.course_type, a.woo_product_name
        FROM appointments a
        JOIN leads l ON l.id = a.lead_id
        JOIN courses c ON c.id = a.course_id
        WHERE $whereSQL
        ORDER BY a.created_at DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

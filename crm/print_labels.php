<?php
require_once 'config.php';
requireLogin();

$db = getDB();

$printType = trim($_POST['print_type'] ?? 'standard');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (empty($_POST['appt_ids']) && $printType !== 'company')) {
    die("No orders selected for printing.");
}

$appt_ids = !empty($_POST['appt_ids']) ? array_map('intval', $_POST['appt_ids']) : [];
$labels = [];

if (!empty($appt_ids)) {
    $placeholders = str_repeat('?,', count($appt_ids) - 1) . '?';

    // ── Fetch Orders ─────────────────────────────────────────────────────────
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
        die("Selected orders could not be found.");
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print Shipping Labels</title>
    <style>
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            margin: 0;
            padding: 20px;
            background: #f4f4f4;
        }
        
        .print-controls {
            margin-bottom: 20px;
            text-align: center;
        }

        .btn {
            background: #0f172a;
            color: white;
            border: none;
            padding: 10px 20px;
            font-size: 16px;
            border-radius: 5px;
            cursor: pointer;
        }

        .labels-container {
            display: grid;
            grid-template-columns: repeat(2, 1fr); /* 2 labels per row */
            gap: 20px;
            max-width: 800px;
            margin: 0 auto;
        }

        .label-card {
            background: white;
            border: 2px solid #000;
            border-radius: 10px;
            padding: 20px;
            page-break-inside: avoid;
            position: relative;
            min-height: 150px;
            box-sizing: border-box;
        }

        .company-label {
            text-align: left;
            min-height: 150px;
            padding: 20px;
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            justify-content: flex-start; /* Move to top */
        }

        .company-from {
            line-height: 1.4;
        }

        .receiver-name {
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 5px;
            text-transform: uppercase;
        }

        .receiver-address {
            font-size: 14px;
            line-height: 1.4;
            margin-bottom: 10px;
        }

        .order-ref {
            position: absolute;
            bottom: 10px;
            right: 15px;
            font-size: 12px;
            font-weight: bold;
            color: #666;
        }

        @media print {
            @page {
                size: A4;
                margin: 10mm;
            }
            body {
                background: white;
                padding: 0;
                margin: 0;
            }
            .print-controls {
                display: none;
            }
            .labels-container {
                gap: 5mm; /* Reduced gap to fit more rows */
                max-width: none;
                margin: 0;
                page-break-after: always;
            }
            .label-card {
                border: 1px solid #000;
                min-height: 48mm; /* Adjusted for 5 rows */
            }
            .company-label {
                min-height: 48mm;
                padding: 10mm 8mm; /* Reduced padding for better alignment */
            }
        }
    </style>
</head>
<body onload="window.print()">

    <div class="print-controls">
        <button class="btn" onclick="window.print()">🖨️ Print Labels</button>
        <p style="font-size: 13px; color: #666;">If the print dialog does not open automatically, click the button above.</p>
    </div>

    <?php if ($printType === 'company'): ?>
        <?php
            $labelsPerPage = 10; // 2 columns x 5 rows
            $pageCount = isset($_POST['page_count']) ? (int)$_POST['page_count'] : 1;
            if ($pageCount < 1) $pageCount = 1;
            
            for ($p = 0; $p < $pageCount; $p++):
        ?>
        <div class="labels-container">
            <?php for ($i = 0; $i < $labelsPerPage; $i++): ?>
            <div class="label-card company-label">
                <span style="font-size:15px;color:#555;">from :</span>
                <span style="font-size:30px;font-weight:bold;margin-top:5px;">Excel hearing</span>
                <div style="font-size:16px;margin-top:10px;line-height:1.4;font-weight:500;">
                    The Business Centre, Edward St<br>
                    Redditch B97 6HA, United Kingdom
                </div>
            </div>
            <?php endfor; ?>
        </div>
        <?php endfor; ?>
    <?php else: ?>
        <div class="labels-container">
            <?php foreach ($labels as $label):
                $shipFName = $label['shipping_first_name'] ?: $label['first_name'];
                $shipLName = $label['shipping_last_name'] ?: $label['last_name'];
                $rName = trim(clean($shipFName . ' ' . $shipLName)) ?: 'Customer';
                $rPhone = clean($label['appt_ship_phone'] ?: ($label['shipping_phone'] ?: $label['phone']));

                if (!empty($label['appt_ship_addr1'])) {
                    $addrParts = [
                        $label['appt_ship_addr1'],
                        $label['appt_ship_addr2'],
                        $label['appt_ship_city'],
                        $label['appt_ship_county'],
                        $label['appt_ship_postcode'],
                        $label['appt_ship_country']
                    ];
                } else if (!empty($label['shipping_address_line1'])) {
                    $addrParts = [
                        $label['shipping_address_line1'],
                        $label['shipping_address_line2'],
                        $label['shipping_city'],
                        $label['shipping_county'],
                        $label['shipping_postcode'],
                        $label['shipping_country']
                    ];
                } else {
                    $addrParts = [
                        $label['address_line1'],
                        $label['city'],
                        $label['postcode']
                    ];
                }

                $addrClean = array_filter($addrParts);
                $rAddress = '';
                if (count($addrClean) > 0) {
                    $rAddress .= clean(array_shift($addrClean)) . '<br>';
                    if (count($addrClean) > 2) {
                        $rAddress .= clean(array_shift($addrClean)) . '<br>';
                    }
                    $rAddress .= clean(implode(', ', $addrClean));
                } else {
                    $rAddress = 'No address provided';
                }
            ?>
            <div class="label-card">
                <div class="receiver-name"><?= $rName ?></div>

                <div class="receiver-address">
                    <?= $rAddress ?>
                </div>

                <?php if ($rPhone): ?>
                <div style="font-size: 12px; margin-top: 10px;">
                    <strong>Phone:</strong> <?= $rPhone ?>
                </div>
                <?php endif; ?>

                <div class="order-ref">
                    <div style="margin-bottom: 2px;"><?= clean($label['course_name'] ?: $label['woo_product_name']) ?></div>
                    <?= $label['woo_order_id'] ? 'Order #' . clean($label['woo_order_id']) : 'CRM Ref: ' . $label['id'] ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</body>
</html>

<?php
/**
 * Admin export handlers: export (CSV), print_labels (PDF), invoice_pdf (PDF)
 */

function admin_export(array $user): void
{
    admin_require_role($user);
    $db   = getDB();
    $b    = body();
    $type = s($b['type'] ?? $_GET['type'] ?? 'leads');

    $allowed = ['leads','appointments','form_leads'];
    if (!in_array($type, $allowed, true)) {
        respond(false, 'type must be leads, appointments, or form_leads.', [], 400, 'ERR_VALIDATION');
    }

    // Override to CSV before any output
    header('Content-Type: text/csv; charset=utf-8', true);
    header('Content-Disposition: attachment; filename="' . $type . '_export_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

    if ($type === 'leads') {
        fputcsv($out, ['ID','First Name','Last Name','Email','Phone','Status','Source','Qualification','City','Postcode','Created At']);
        $rows = $db->query("
            SELECT id, first_name, last_name, email, phone, status, source, qualification, city, postcode, created_at
            FROM leads WHERE archived = 0 ORDER BY created_at DESC
        ")->fetchAll();
        foreach ($rows as $r) {
            fputcsv($out, [$r['id'],$r['first_name'],$r['last_name'],$r['email'],$r['phone'],$r['status'],$r['source'],$r['qualification'],$r['city'],$r['postcode'],$r['created_at']]);
        }

    } elseif ($type === 'appointments') {
        fputcsv($out, ['ID','Ref','Date','Time','Status','Course','Location','Student','Email','Phone','Amount Paid','Payment Method','Created At']);
        $rows = $db->query("
            SELECT a.id, a.appointment_ref, a.appointment_date, a.appointment_time, a.status,
                   COALESCE(a.woo_product_name, c.name) AS course_name,
                   a.training_location,
                   CONCAT(l.first_name,' ',l.last_name) AS student_name,
                   l.email, l.phone, a.amount_paid, a.payment_method, a.created_at
            FROM appointments a
            JOIN leads l ON l.id = a.lead_id
            LEFT JOIN courses c ON c.id = a.course_id
            WHERE a.archived = 0 ORDER BY a.appointment_date DESC
        ")->fetchAll();
        foreach ($rows as $r) {
            fputcsv($out, [$r['id'],$r['appointment_ref'],$r['appointment_date'],$r['appointment_time'],$r['status'],$r['course_name'],$r['training_location'],$r['student_name'],$r['email'],$r['phone'],$r['amount_paid'],$r['payment_method'],$r['created_at']]);
        }

    } elseif ($type === 'form_leads') {
        fputcsv($out, ['ID','First Name','Last Name','Email','Phone','Status','Source','City','Postcode','Created At']);
        $rows = $db->query("
            SELECT id, first_name, last_name, email, phone, status, source, city, postcode, created_at
            FROM leads WHERE lead_type = 'form' ORDER BY created_at DESC
        ")->fetchAll();
        foreach ($rows as $r) {
            fputcsv($out, [$r['id'],$r['first_name'],$r['last_name'],$r['email'],$r['phone'],$r['status'],$r['source'],$r['city'],$r['postcode'],$r['created_at']]);
        }
    }

    fclose($out);
    exit;
}

function admin_print_labels(array $user): void
{
    $db      = getDB();
    $idsRaw  = sget('appointment_ids');
    if (!$idsRaw) respond(false, 'appointment_ids is required.', [], 400, 'ERR_VALIDATION');

    $ids = array_filter(array_map('intval', explode(',', $idsRaw)));
    if (empty($ids)) respond(false, 'No valid appointment IDs.', [], 400, 'ERR_VALIDATION');

    $ph   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("
        SELECT a.woo_order_id, a.id, a.woo_product_name,
               a.shipping_first_name, a.shipping_last_name,
               a.shipping_address_line1 AS appt_ship_addr1,
               a.shipping_address_line2 AS appt_ship_addr2,
               a.shipping_city AS appt_ship_city,
               a.shipping_county AS appt_ship_county,
               a.shipping_postcode AS appt_ship_postcode,
               a.shipping_country AS appt_ship_country,
               a.shipping_phone AS appt_ship_phone,
               l.first_name, l.last_name,
               l.shipping_address_line1, l.shipping_address_line2,
               l.shipping_city, l.shipping_county, l.shipping_postcode,
               l.shipping_country, l.shipping_phone, l.phone,
               l.address_line1, l.city, l.postcode,
               c.name AS course_name
        FROM appointments a
        JOIN leads l ON l.id = a.lead_id
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE a.id IN ({$ph})
    ");
    $stmt->execute($ids);
    $labels = $stmt->fetchAll();

    if (empty($labels)) respond(false, 'No appointments found.', [], 404, 'ERR_NOT_FOUND');

    // Build HTML labels
    $labelHtml = '';
    foreach ($labels as $l) {
        $name = trim(($l['shipping_first_name'] ?: $l['first_name']) . ' ' . ($l['shipping_last_name'] ?: $l['last_name']));
        $addr = implode(', ', array_filter([
            $l['appt_ship_addr1'] ?: $l['shipping_address_line1'] ?: $l['address_line1'] ?? '',
            $l['appt_ship_city']  ?: $l['shipping_city']  ?: $l['city']  ?? '',
            $l['appt_ship_postcode'] ?: $l['shipping_postcode'] ?: $l['postcode'] ?? '',
            $l['appt_ship_country']  ?: $l['shipping_country'] ?? '',
        ]));
        $phone = $l['appt_ship_phone'] ?: $l['shipping_phone'] ?: $l['phone'] ?? '';
        $order = $l['woo_order_id'] ? "Order #" . htmlspecialchars($l['woo_order_id']) : "Appt #" . $l['id'];
        $prod  = htmlspecialchars($l['woo_product_name'] ?: $l['course_name'] ?: '');

        $labelHtml .= <<<HTML
<div class="label">
  <div class="order">{$order}</div>
  <div class="product">{$prod}</div>
  <div class="name">{$name}</div>
  <div class="addr">{$addr}</div>
  <div class="phone">{$phone}</div>
</div>
HTML;
    }

    $html = <<<HTML
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; margin:0; }
  .label { border: 1px solid #000; padding: 12px 16px; margin: 8px; width: 280px; display: inline-block; page-break-inside: avoid; }
  .order { font-size: 9px; color: #666; margin-bottom: 4px; }
  .product { font-size: 10px; color: #333; margin-bottom: 6px; }
  .name { font-size: 14px; font-weight: bold; }
  .addr { margin-top: 4px; line-height: 1.5; }
  .phone { margin-top: 4px; color: #555; }
</style></head><body>{$labelHtml}</body></html>
HTML;

    require_once __DIR__ . '/../../includes/dompdf/autoload.inc.php';
    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    header('Content-Type: application/pdf', true);
    header('Content-Disposition: attachment; filename="labels-' . date('Y-m-d') . '.pdf"');
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $dompdf->output();
    exit;
}

function admin_invoice_pdf(array $user): void
{
    $db = getDB();
    $id = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("
        SELECT a.*,
               COALESCE(a.woo_product_name, c.name) AS course_name,
               l.first_name, l.last_name, l.email AS lead_email, l.phone AS lead_phone,
               l.address_line1, l.city, l.postcode, l.country
        FROM   appointments a
        JOIN   leads l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  a.id = ? LIMIT 1
    ");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    $ref      = htmlspecialchars($appt['appointment_ref'] ?? "INV-{$id}");
    $student  = htmlspecialchars(trim($appt['first_name'] . ' ' . $appt['last_name']));
    $email    = htmlspecialchars($appt['lead_email'] ?? '');
    $phone    = htmlspecialchars($appt['lead_phone'] ?? '');
    $addr     = htmlspecialchars(implode(', ', array_filter([$appt['address_line1'] ?? '',$appt['city'] ?? '',$appt['postcode'] ?? '',$appt['country'] ?? ''])));
    $course   = htmlspecialchars($appt['course_name'] ?? 'N/A');
    $apptDate = $appt['appointment_date'] ? date('d F Y', strtotime($appt['appointment_date'])) : 'N/A';
    $payDate  = $appt['payment_date']     ? date('d F Y', strtotime($appt['payment_date']))     : 'N/A';
    $amount   = number_format((float)($appt['amount_paid'] ?? 0), 2);
    $payMethod= htmlspecialchars($appt['payment_method'] ?? 'N/A');
    $payRef   = htmlspecialchars($appt['payment_ref'] ?? '');
    $location = htmlspecialchars($appt['training_location'] ?? 'N/A');
    $status   = htmlspecialchars(ucfirst($appt['status'] ?? ''));
    $today    = date('d F Y');

    $html = <<<HTML
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<style>
  body{font-family:DejaVu Sans,sans-serif;font-size:12px;color:#1a1a2e;margin:0;padding:0}
  .header{background:#1a1a2e;color:#fff;padding:24px 32px}
  .header h1{margin:0;font-size:22px;letter-spacing:1px}
  .header p{margin:4px 0 0;font-size:11px;opacity:.75}
  .body{padding:28px 32px}
  .row{display:flex;justify-content:space-between;margin-bottom:24px}
  .block{width:48%}
  .block h3{margin:0 0 8px;font-size:11px;text-transform:uppercase;color:#6b7280;letter-spacing:.5px}
  .block p{margin:2px 0}
  table{width:100%;border-collapse:collapse;margin-top:16px}
  th{background:#f3f4f6;text-align:left;padding:8px 10px;font-size:11px;text-transform:uppercase;color:#6b7280}
  td{padding:10px;border-bottom:1px solid #f3f4f6;vertical-align:top}
  .total{text-align:right;margin-top:12px;font-size:14px;font-weight:bold}
  .badge{display:inline-block;padding:3px 10px;border-radius:12px;font-size:10px;background:#dcfce7;color:#166534}
  .footer{margin-top:40px;padding-top:12px;border-top:1px solid #e5e7eb;font-size:10px;color:#9ca3af;text-align:center}
</style></head><body>
<div class="header"><h1>Excel Hearing — Invoice</h1><p>Generated: {$today}</p></div>
<div class="body">
  <div class="row">
    <div class="block"><h3>Invoice Details</h3>
      <p><strong>Ref:</strong> {$ref}</p>
      <p><strong>Course Date:</strong> {$apptDate}</p>
      <p><strong>Payment Date:</strong> {$payDate}</p>
      <p><strong>Status:</strong> <span class="badge">{$status}</span></p>
    </div>
    <div class="block"><h3>Student</h3>
      <p><strong>{$student}</strong></p><p>{$email}</p><p>{$phone}</p><p>{$addr}</p>
    </div>
  </div>
  <table>
    <thead><tr><th>Description</th><th>Location</th><th>Payment Method</th><th>Ref</th><th style="text-align:right">Amount</th></tr></thead>
    <tbody><tr><td>{$course}</td><td>{$location}</td><td>{$payMethod}</td><td>{$payRef}</td><td style="text-align:right">£{$amount}</td></tr></tbody>
  </table>
  <div class="total">Total Paid: £{$amount}</div>
  <div class="footer">Excel Hearing · info@excelhearing.co.uk · Generated automatically.</div>
</div></body></html>
HTML;

    require_once __DIR__ . '/../../includes/dompdf/autoload.inc.php';
    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    $filename = 'invoice-' . preg_replace('/[^A-Za-z0-9\-]/', '', $ref) . '.pdf';
    header('Content-Type: application/pdf', true);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $dompdf->output();
    exit;
}

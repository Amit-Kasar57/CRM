<?php
/**
 * Invoice PDF generator.
 *
 * Renders the HTML template stored in `crm_settings.invoice_template_html`
 * (configured via Settings → Invoice Template), substitutes order / lead /
 * appointment data into the {{Tags}}, and converts the result to a PDF using
 * Dompdf. Used by:
 *   - email_template_edit.php  (Send Now)
 *   - email_process.php        (queued sender)
 *
 * Returns an associative array:
 *   ['ok' => bool, 'filename' => string|null, 'path' => string|null, 'error' => string|null]
 *
 * Filenames returned are RELATIVE to uploads/email_attachments/ so they can be
 * passed straight to sendEmail($attachments) which already prefixes that dir.
 *
 * INSTALL DOMPDF (one-time, on the server):
 *   1. Download the latest "dompdf-*.zip" from
 *      https://github.com/dompdf/dompdf/releases (the asset that already
 *      includes vendor/ — usually named "dompdf-x.y.z.zip", NOT the source).
 *   2. Extract so you end up with App/crm/includes/dompdf/autoload.inc.php
 *      (i.e. the autoload file lives at this exact path).
 *   3. Make sure App/crm/uploads/email_attachments/ is writable (already is,
 *      since email attachments use it).
 * Once Dompdf is in place, no code changes are needed — this helper auto-detects it.
 */

if (!function_exists('renderInvoicePdfForLeadAppointment')) {

/**
 * Build the lookup map used to swap {{Tags}} in the invoice template.
 * Keys are the literal tags (e.g. '{{Name}}'); values are the substitutions.
 */
function buildInvoiceVars(array $row, array $items = [], string $currency = '£'): array
{
    $first = trim($row['first_name'] ?? '');
    $last  = trim($row['last_name']  ?? '');
    $full  = trim($first . ' ' . $last);
    $preferred = trim($row['preferred_name'] ?? '') ?: $first;

    $orderDate = '';
    if (!empty($row['order_date'])) {
        $ts = strtotime($row['order_date']);
        $orderDate = $ts ? date('d-m-Y', $ts) : (string) $row['order_date'];
    }
    $apptDate = '';
    if (!empty($row['appointment_date']) && $row['appointment_date'] !== '0000-00-00') {
        $ts = strtotime($row['appointment_date']);
        $apptDate = $ts ? date('d F, Y', $ts) : (string) $row['appointment_date'];
    }
    $apptTime = '';
    if (!empty($row['appointment_time'])) {
        $ts = strtotime('1970-01-01 ' . $row['appointment_time']);
        $apptTime = $ts !== false ? date('g:i A', $ts) : (string) $row['appointment_time'];
    }
    $paymentDate = '';
    if (!empty($row['payment_date'])) {
        $ts = strtotime($row['payment_date']);
        $paymentDate = $ts ? date('d-m-Y', $ts) : (string) $row['payment_date'];
    }
    $shippingDate = '';
    if (!empty($row['shipping_date']) && $row['shipping_date'] !== '0000-00-00') {
        $ts = strtotime($row['shipping_date']);
        $shippingDate = $ts ? date('d-m-Y', $ts) : (string) $row['shipping_date'];
    }
    $leadDate = '';
    if (!empty($row['lead_date']) && $row['lead_date'] !== '0000-00-00') {
        $ts = strtotime($row['lead_date']);
        $leadDate = $ts ? date('d-m-Y', $ts) : (string) $row['lead_date'];
    }

    $invoiceNumber = (string) ($row['woo_order_id'] ?? $row['order_ref'] ?? $row['appt_id'] ?? $row['lead_id'] ?? '');

    $billLines = array_filter([
        $row['address_line1'] ?? '',
        $row['address_line2'] ?? '',
        $row['city']          ?? '',
        $row['county']        ?? '',
        $row['postcode']      ?? '',
        $row['country']       ?? '',
    ]);
    $shipLines = array_filter([
        $row['shipping_address_line1'] ?? '',
        $row['shipping_address_line2'] ?? '',
        $row['shipping_city']          ?? '',
        $row['shipping_county']        ?? '',
        $row['shipping_postcode']      ?? '',
        $row['shipping_country']       ?? '',
    ]);

    $money = function ($v) use ($currency) {
        return $currency . number_format((float) $v, 2);
    };

    $subtotal = 0.0;
    foreach ($items as $it) {
        $subtotal += ((float) ($it['unit_price'] ?? 0)) * ((int) ($it['quantity'] ?? 1));
    }
    if ($subtotal <= 0 && isset($row['amount_paid'])) {
        $subtotal = (float) $row['amount_paid'];
    }
    $total = $subtotal; // shipping cost not tracked separately in CRM yet

    $firstItem = $items[0] ?? [];

    return [
        // Customer
        '{{Name}}'           => $full,
        '{{FirstName}}'      => $first,
        '{{LastName}}'       => $last,
        '{{PreferredName}}'  => $preferred,
        '{{Email}}'          => trim($row['email'] ?? ''),
        '{{Phone}}'          => trim($row['phone'] ?? ''),
        '{{Gender}}'         => trim($row['gender'] ?? ''),

        // Order / lead identifiers
        '{{InvoiceNumber}}'  => $invoiceNumber,
        '{{OrderRef}}'       => (string) ($row['order_ref']    ?? ''),
        '{{WooOrderId}}'     => (string) ($row['woo_order_id'] ?? ''),
        '{{LeadId}}'         => (string) ($row['lead_id']      ?? ''),
        '{{OrderDate}}'      => $orderDate,
        '{{OrderStatus}}'    => ucfirst((string) ($row['status']           ?? '')),
        '{{LeadStatus}}'     => ucfirst((string) ($row['lead_status']      ?? '')),
        '{{LeadDate}}'       => $leadDate,
        '{{Source}}'         => (string) ($row['source']          ?? ''),
        '{{ShippingStatus}}' => ucfirst((string) ($row['shipping_status']  ?? '')),
        '{{ShippingDate}}'   => $shippingDate,

        // Billing
        '{{BillingAddressLine1}}' => (string) ($row['address_line1'] ?? ''),
        '{{BillingAddressLine2}}' => (string) ($row['address_line2'] ?? ''),
        '{{BillingCity}}'         => (string) ($row['city']          ?? ''),
        '{{BillingCounty}}'       => (string) ($row['county']        ?? ''),
        '{{BillingPostcode}}'     => (string) ($row['postcode']      ?? ''),
        '{{BillingCountry}}'      => (string) ($row['country']       ?? ''),
        '{{BillingAddress}}'      => implode('<br>', array_map('htmlspecialchars', $billLines)),

        // Shipping
        '{{ShippingName}}'         => $full,
        '{{ShippingAddressLine1}}' => (string) ($row['shipping_address_line1'] ?? ''),
        '{{ShippingAddressLine2}}' => (string) ($row['shipping_address_line2'] ?? ''),
        '{{ShippingCity}}'         => (string) ($row['shipping_city']          ?? ''),
        '{{ShippingCounty}}'       => (string) ($row['shipping_county']        ?? ''),
        '{{ShippingPostcode}}'     => (string) ($row['shipping_postcode']      ?? ''),
        '{{ShippingCountry}}'      => (string) ($row['shipping_country']       ?? ''),
        '{{ShippingPhone}}'        => (string) ($row['shipping_phone']         ?? $row['phone'] ?? ''),
        '{{ShippingAddress}}'      => implode('<br>', array_map('htmlspecialchars', $shipLines)),

        // Product / course (single-line summary; for full table use {{ItemsTable}})
        '{{ProductName}}'      => (string) ($firstItem['name']        ?? $row['woo_product_name'] ?? $row['course_name'] ?? ''),
        '{{CourseName}}'       => (string) ($row['course_name']       ?? $row['woo_product_name'] ?? ''),
        '{{CourseType}}'       => (string) ($row['course_type']       ?? $row['appt_course_type'] ?? ''),
        '{{AppointmentRef}}'   => (string) ($row['appointment_ref']   ?? ''),
        '{{AppointmentDate}}'  => $apptDate,
        '{{AppointmentTime}}'  => $apptTime,
        '{{TrainingLocation}}' => (string) ($row['training_location'] ?? ''),
        '{{TrainingAddress}}'  => (string) ($row['training_address']  ?? ''),
        '{{Quantity}}'         => (string) ($firstItem['quantity']    ?? '1'),
        '{{UnitPrice}}'        => $money($firstItem['unit_price'] ?? $row['amount_paid'] ?? 0),
        '{{LineTotal}}'        => $money(((float) ($firstItem['unit_price'] ?? 0)) * ((int) ($firstItem['quantity'] ?? 1))),

        // Items table — built below
        '{{ItemsTable}}'       => buildInvoiceItemsTableHtml($items, $row, $money),
        '{{ItemsCount}}'       => (string) max(count($items), 1),

        // Totals & payment
        '{{Subtotal}}'        => $money($subtotal),
        '{{ShippingMethod}}'  => 'Free shipping',
        '{{ShippingAmount}}'  => $money(0),
        '{{Total}}'           => $money($total),
        '{{AmountPaid}}'      => $money($row['amount_paid']     ?? 0),
        '{{TransactionFee}}'  => $money($row['transaction_fee'] ?? 0),
        '{{PaymentMethod}}'   => (string) ($row['payment_method'] ?? ''),
        '{{PaymentRef}}'      => (string) ($row['payment_ref']    ?? ''),
        '{{PaymentDate}}'     => $paymentDate,
        '{{Currency}}'        => $currency,
    ];
}

/**
 * Build one <tr> per order item for {{ItemsTable}}.
 * Falls back to a single row built from the appointment when there is no
 * separate items table (current CRM schema stores one product per appointment).
 */
function buildInvoiceItemsTableHtml(array $items, array $row, callable $money): string
{
    if (!$items) {
        $name      = (string) ($row['woo_product_name'] ?? $row['course_name'] ?? 'Item');
        $type      = (string) ($row['course_type'] ?? $row['appt_course_type'] ?? '');
        $unitPrice = (float)  ($row['amount_paid'] ?? 0);
        $items = [[
            'name'       => $name,
            'meta'       => $type ? 'Course Type : ' . $type : '',
            'quantity'   => 1,
            'unit_price' => $unitPrice,
        ]];
    }

    $rows = '';
    foreach ($items as $i => $it) {
        $sn   = $i + 1;
        $name = htmlspecialchars((string) ($it['name'] ?? ''));
        $meta = htmlspecialchars((string) ($it['meta'] ?? ''));
        $qty  = (int) ($it['quantity'] ?? 1);
        $up   = (float) ($it['unit_price'] ?? 0);
        $line = $up * $qty;

        $rows .= '<tr style="border-bottom:1px solid #f1f5f9">'
              .  '<td style="padding:18px 14px;color:#64748b;vertical-align:top">' . $sn . '</td>'
              .  '<td style="padding:18px 14px;vertical-align:top">'
              .    '<div style="color:#1e293b">' . $name . '</div>'
              .    ($meta ? '<div style="color:#64748b;font-size:11px;margin-top:4px">' . $meta . '</div>' : '')
              .  '</td>'
              .  '<td style="padding:18px 14px;text-align:center;color:#64748b;vertical-align:top">' . $qty . '</td>'
              .  '<td style="padding:18px 14px;text-align:right;color:#64748b;vertical-align:top">' . $money($up)   . '</td>'
              .  '<td style="padding:18px 14px;text-align:right;color:#0f172a;font-weight:600;vertical-align:top">' . $money($line) . '</td>'
              . '</tr>';
    }
    return $rows;
}

/**
 * Load the saved invoice template HTML from crm_settings.
 */
function loadInvoiceTemplateHtml(PDO $db): string
{
    try {
        $s = $db->prepare("SELECT setting_value FROM crm_settings WHERE setting_key = 'invoice_template_html' LIMIT 1");
        $s->execute();
        $v = $s->fetchColumn();
        return ($v !== false && $v !== null) ? (string) $v : '';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Pull the order / lead / appointment data we need to render the invoice for
 * a given lead (and optional appointment).
 */
function loadInvoiceContextForLead(PDO $db, int $leadId, ?int $appointmentId = null): ?array
{
    try {
        $sql = "SELECT l.*,
                       l.status AS lead_status,
                       a.id   AS appt_id,
                       a.appointment_ref,
                       a.appointment_date, a.appointment_time,
                       a.course_type AS appt_course_type,
                       a.status, a.shipping_status, a.shipping_date,
                       a.training_location, a.training_address,
                       a.amount_paid, a.transaction_fee,
                       a.payment_method, a.payment_ref, a.payment_date,
                       a.woo_product_name, a.woo_order_id, a.order_ref,
                       a.created_at AS order_date,
                       c.name AS course_name
                FROM   leads l
                LEFT   JOIN appointments a
                       ON a.lead_id = l.id
                       AND (a.archived IS NULL OR a.archived = 0)
                       " . ($appointmentId ? "AND a.id = ?" : "AND a.status <> 'cancelled'") . "
                LEFT   JOIN courses c ON c.id = a.course_id
                WHERE  l.id = ?
                ORDER  BY a.appointment_date DESC, a.id DESC
                LIMIT  1";
        $stmt = $db->prepare($sql);
        $stmt->execute($appointmentId ? [$appointmentId, $leadId] : [$leadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Generate an invoice PDF for a (lead, optional appointment) and save it to
 * uploads/email_attachments/. Returns the relative filename.
 */
function generateInvoicePdf(PDO $db, int $leadId, ?int $appointmentId = null): array
{
    $tpl = loadInvoiceTemplateHtml($db);
    if ($tpl === '') {
        return ['ok' => false, 'filename' => null, 'path' => null,
                'error' => 'Invoice template is empty. Set it in Settings → Invoice Template.'];
    }
    $ctx = loadInvoiceContextForLead($db, $leadId, $appointmentId);
    if (!$ctx) {
        return ['ok' => false, 'filename' => null, 'path' => null,
                'error' => 'Could not load order data for lead #' . $leadId . '.'];
    }

    $vars = buildInvoiceVars($ctx, [], '£');
    $html = strtr($tpl, $vars);

    // Strip the on-screen "Print or Save as PDF" button — it's noise inside a PDF
    $html = preg_replace('#<!-- Print Button -->.*?</div>\s*</div>#s', '', $html);
    $html = preg_replace('#<button[^>]*window\.print[^>]*>.*?</button>#is', '', $html);

    // Locate Dompdf — try the canonical path first, then common alternatives
    // (Composer vendor/, versioned release folder like dompdf-3.0.0/, etc.).
    $candidates = [
        __DIR__ . '/dompdf/autoload.inc.php',
        __DIR__ . '/dompdf/vendor/autoload.php',
        __DIR__ . '/../vendor/autoload.php',
    ];
    foreach (glob(__DIR__ . '/dompdf*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (file_exists($dir . '/autoload.inc.php'))      $candidates[] = $dir . '/autoload.inc.php';
        if (file_exists($dir . '/vendor/autoload.php'))   $candidates[] = $dir . '/vendor/autoload.php';
    }
    $dompdfAutoload = null;
    foreach ($candidates as $c) {
        if (file_exists($c)) { $dompdfAutoload = $c; break; }
    }
    if ($dompdfAutoload === null) {
        return ['ok' => false, 'filename' => null, 'path' => null,
                'error' => 'Dompdf autoload not found. Looked in: ' . implode(', ', $candidates)
                         . '. Expected file: includes/dompdf/autoload.inc.php (or includes/dompdf/vendor/autoload.php).'];
    }
    require_once $dompdfAutoload;
    if (!class_exists('Dompdf\\Dompdf')) {
        return ['ok' => false, 'filename' => null, 'path' => null,
                'error' => 'Loaded ' . $dompdfAutoload . ' but Dompdf\\Dompdf class is missing.'];
    }

    try {
        $opts = new \Dompdf\Options();
        $opts->set('isHtml5ParserEnabled', true);
        $opts->set('isRemoteEnabled',      true);   // allow logo URL etc.
        $opts->set('defaultFont',          'DejaVu Sans');

        $dompdf = new \Dompdf\Dompdf($opts);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $uploadDir = __DIR__ . '/../uploads/email_attachments/';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }

        $invoiceNumber = (string) ($ctx['woo_order_id'] ?? $ctx['order_ref'] ?? $ctx['appt_id'] ?? $leadId);
        $invoiceNumber = preg_replace('/[^A-Za-z0-9_-]/', '', $invoiceNumber) ?: ('lead-' . $leadId);
        $filename = 'invoice_' . $invoiceNumber . '_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(3)), 0, 6) . '.pdf';
        $fullPath = $uploadDir . $filename;
        file_put_contents($fullPath, $dompdf->output());

        return ['ok' => true, 'filename' => $filename, 'path' => $fullPath, 'error' => null];
    } catch (Throwable $e) {
        return ['ok' => false, 'filename' => null, 'path' => null,
                'error' => 'Dompdf error: ' . $e->getMessage()];
    }
}

/**
 * Convenience wrapper: given an email queue row (or any array containing
 * lead_id / appointment_id), generate the invoice PDF.
 */
function generateInvoicePdfForRow(PDO $db, array $row): array
{
    $leadId = (int) ($row['lead_id'] ?? 0);
    $apptId = (int) ($row['appointment_id'] ?? $row['appt_id'] ?? 0);
    if (!$leadId && $apptId) {
        try {
            $s = $db->prepare("SELECT lead_id FROM appointments WHERE id = ?");
            $s->execute([$apptId]);
            $leadId = (int) $s->fetchColumn();
        } catch (Throwable $e) {}
    }
    if (!$leadId) {
        return ['ok' => false, 'filename' => null, 'path' => null,
                'error' => 'No lead_id available to generate invoice.'];
    }
    return generateInvoicePdf($db, $leadId, $apptId ?: null);
}

function renderInvoicePdfForLeadAppointment() {} // marker so the function_exists() guard above works

}

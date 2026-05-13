<?php
/**
 * Invoice PDF download: invoice_pdf
 * GET ?action=invoice_pdf&id=<appointment_id>
 * Returns a PDF file attachment.
 */

function handle_invoice_pdf(): void
{
    $claims = auth_required();
    $db     = getDB();
    $id     = iget('id');
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    // Fetch appointment + lead + course details
    $stmt = $db->prepare("
        SELECT a.*,
               COALESCE(a.woo_product_name, c.name) AS course_name,
               l.first_name, l.last_name, l.email AS lead_email, l.phone AS lead_phone,
               l.address_line1, l.city, l.postcode, l.country
        FROM   appointments a
        JOIN   leads   l ON l.id = a.lead_id
        LEFT   JOIN courses c ON c.id = a.course_id
        WHERE  a.id = ?
        LIMIT  1
    ");
    $stmt->execute([$id]);
    $appt = $stmt->fetch();
    if (!$appt) respond(false, 'Appointment not found.', [], 404, 'ERR_NOT_FOUND');

    // Non-admin staff can only view invoices for their own leads (no restriction here — all staff see all)
    // If role-based filtering is ever needed, add it here.

    // Build HTML invoice
    $ref        = htmlspecialchars($appt['appointment_ref'] ?? "INV-{$id}");
    $student    = htmlspecialchars(trim($appt['first_name'] . ' ' . $appt['last_name']));
    $email      = htmlspecialchars($appt['lead_email'] ?? '');
    $phone      = htmlspecialchars($appt['lead_phone'] ?? '');
    $addr       = htmlspecialchars(implode(', ', array_filter([
        $appt['address_line1'] ?? '',
        $appt['city']          ?? '',
        $appt['postcode']      ?? '',
        $appt['country']       ?? '',
    ])));
    $course     = htmlspecialchars($appt['course_name'] ?? 'N/A');
    $apptDate   = $appt['appointment_date'] ? date('d F Y', strtotime($appt['appointment_date'])) : 'N/A';
    $payDate    = $appt['payment_date']     ? date('d F Y', strtotime($appt['payment_date']))     : 'N/A';
    $amount     = number_format((float)($appt['amount_paid'] ?? 0), 2);
    $fee        = number_format((float)($appt['transaction_fee'] ?? 0), 2);
    $net        = number_format(max(0, (float)($appt['amount_paid'] ?? 0) - (float)($appt['transaction_fee'] ?? 0)), 2);
    $payMethod  = htmlspecialchars($appt['payment_method'] ?? 'N/A');
    $payRef     = htmlspecialchars($appt['payment_ref'] ?? '');
    $location   = htmlspecialchars($appt['training_location'] ?? 'N/A');
    $status     = htmlspecialchars(ucfirst($appt['status'] ?? ''));
    $today      = date('d F Y');

    $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
  body      { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1a1a2e; margin: 0; padding: 0; }
  .header   { background: #1a1a2e; color: #fff; padding: 24px 32px; }
  .header h1{ margin: 0; font-size: 22px; letter-spacing: 1px; }
  .header p { margin: 4px 0 0; font-size: 11px; opacity: .75; }
  .body     { padding: 28px 32px; }
  .row      { display: flex; justify-content: space-between; margin-bottom: 24px; }
  .block    { width: 48%; }
  .block h3 { margin: 0 0 8px; font-size: 11px; text-transform: uppercase; color: #6b7280; letter-spacing: .5px; }
  .block p  { margin: 2px 0; }
  table     { width: 100%; border-collapse: collapse; margin-top: 16px; }
  th        { background: #f3f4f6; text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; color: #6b7280; }
  td        { padding: 10px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
  .total    { text-align: right; margin-top: 12px; font-size: 14px; font-weight: bold; }
  .badge    { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 10px;
              background: #dcfce7; color: #166534; }
  .footer   { margin-top: 40px; padding-top: 12px; border-top: 1px solid #e5e7eb;
              font-size: 10px; color: #9ca3af; text-align: center; }
</style>
</head>
<body>
<div class="header">
  <h1>Excel Hearing — Invoice</h1>
  <p>Generated: {$today}</p>
</div>
<div class="body">
  <div class="row">
    <div class="block">
      <h3>Invoice Details</h3>
      <p><strong>Ref:</strong> {$ref}</p>
      <p><strong>Course Date:</strong> {$apptDate}</p>
      <p><strong>Payment Date:</strong> {$payDate}</p>
      <p><strong>Status:</strong> <span class="badge">{$status}</span></p>
    </div>
    <div class="block">
      <h3>Student</h3>
      <p><strong>{$student}</strong></p>
      <p>{$email}</p>
      <p>{$phone}</p>
      <p>{$addr}</p>
    </div>
  </div>
  <table>
    <thead>
      <tr>
        <th>Description</th>
        <th>Location</th>
        <th>Payment Method</th>
        <th>Ref</th>
        <th style="text-align:right">Amount</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>{$course}</td>
        <td>{$location}</td>
        <td>{$payMethod}</td>
        <td>{$payRef}</td>
        <td style="text-align:right">£{$amount}</td>
      </tr>
    </tbody>
  </table>
  <div class="total">
    Total Paid: £{$amount}
  </div>
  <div class="footer">
    Excel Hearing · info@excelhearing.co.uk · This document was generated automatically.
  </div>
</div>
</body>
</html>
HTML;

    // Render PDF via dompdf
    require_once __DIR__ . '/../includes/dompdf/autoload.inc.php';

    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');

    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    $filename = 'invoice-' . preg_replace('/[^A-Za-z0-9\-]/', '', $ref) . '.pdf';

    // Override JSON content type set by the router — must happen before any output
    header('Content-Type: application/pdf', true);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');

    echo $dompdf->output();
    exit;
}

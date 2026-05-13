<?php
/**
 * Invoice PDF diagnostic.
 *
 * Open this in a browser while logged in as admin:
 *   /crm/invoice_pdf_diag.php           → runs all checks
 *   /crm/invoice_pdf_diag.php?lead=123  → also tries to generate a PDF for lead #123
 *
 * Delete this file after debugging.
 */
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
require_once '../backend/services/InvoiceService.php';
requireLogin();

$user = currentUser();
if (($user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo 'Admin only';
    exit;
}

$db = getDB();

function check(string $name, bool $ok, string $detail = ''): void {
    $color = $ok ? '#16a34a' : '#dc2626';
    $icon  = $ok ? '✓' : '✗';
    echo '<tr><td style="color:' . $color . ';font-weight:bold;font-size:18px;width:30px">' . $icon . '</td>';
    echo '<td style="padding:8px 12px"><strong>' . htmlspecialchars($name) . '</strong>';
    if ($detail) echo '<br><span style="color:#64748b;font-family:ui-monospace,monospace;font-size:11px">' . htmlspecialchars($detail) . '</span>';
    echo '</td></tr>';
}

renderHeader('Invoice PDF Diagnostic', 'settings');
?>
<style>
  .diag table { border-collapse: collapse; width: 100%; }
  .diag td { border-bottom: 1px solid #f1f5f9; vertical-align: top; padding: 10px 8px; }
</style>

<h2 style="margin:0 0 16px">Invoice PDF Diagnostic</h2>
<div class="diag" style="background:white;border:1px solid var(--border);border-radius:10px;padding:16px 20px;max-width:900px">
<table>
<?php
$diag = runInvoiceDiagnostics();

check('crm_settings table exists', $diag['settings_table']['ok'], $diag['settings_table']['detail']);
check('Invoice template HTML saved', $diag['invoice_template']['ok'], $diag['invoice_template']['detail']);
check('email_templates.attach_invoice_pdf column exists', $diag['column_exists']['ok'], $diag['column_exists']['detail']);
if (isset($diag['toggle_on'])) {
    check('At least one template has the toggle ON', $diag['toggle_on']['ok'], $diag['toggle_on']['detail']);
}
check('Dompdf autoload file found', $diag['dompdf_autoload']['ok'], $diag['dompdf_autoload']['detail']);
if (isset($diag['dompdf_class'])) {
    check('Dompdf\\Dompdf class loads', $diag['dompdf_class']['ok'], $diag['dompdf_class']['detail']);
}
check('uploads/email_attachments/ directory exists', $diag['upload_dir']['ok'], $diag['upload_dir']['detail']);
check('uploads/email_attachments/ is writable', $diag['upload_writable']['ok'], $diag['upload_writable']['detail']);

$leadId = (int) ($_GET['lead'] ?? 0);
$testResult = testLeadPdfGeneration($leadId);
if (isset($testResult['ok'])) {
    check('End-to-end PDF generation test', $testResult['ok'],
        $testResult['ok']
            ? 'Wrote ' . $testResult['filename'] . ' (' . (file_exists($testResult['path']) ? filesize($testResult['path']) : '?') . ' bytes) — ' .
              '<a href="uploads/email_attachments/' . htmlspecialchars($testResult['filename']) . '" target="_blank">open</a>'
            : ($testResult['error'] ?? 'unknown error'));
}
?>
</table>
</div>

<p style="margin-top:18px;font-size:12px;color:#64748b;max-width:900px">
Append <code>?lead=ID</code> to test PDF generation for a specific lead.<br>
Once everything is green, delete this file from the server (<code>App/crm/invoice_pdf_diag.php</code>).
</p>

<?php renderFooter(); ?>

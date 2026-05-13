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
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/layout.php';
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
// ── 1. Settings table + saved template ──────────────────────────────────────
$settingsExists = (bool) $db->query("SHOW TABLES LIKE 'crm_settings'")->fetch();
check('crm_settings table exists', $settingsExists, $settingsExists ? '' : 'Visit Settings → Invoice Template once to auto-create it.');

$tpl = '';
if ($settingsExists) {
    $stmt = $db->prepare("SELECT setting_value FROM crm_settings WHERE setting_key='invoice_template_html' LIMIT 1");
    $stmt->execute();
    $tpl = (string) $stmt->fetchColumn();
}
check('Invoice template HTML saved', $tpl !== '',
    $tpl !== '' ? strlen($tpl) . ' chars' : 'Go to Settings → Invoice Template, click Load Default Template, then Save.');

// ── 2. email_templates.attach_invoice_pdf column ────────────────────────────
$colExists = (bool) $db->query("SHOW COLUMNS FROM `email_templates` LIKE 'attach_invoice_pdf'")->fetch();
check('email_templates.attach_invoice_pdf column exists', $colExists,
    $colExists ? '' : 'Visit email_templates.php once to run the migration.');

if ($colExists) {
    $count = (int) $db->query("SELECT COUNT(*) FROM email_templates WHERE attach_invoice_pdf=1")->fetchColumn();
    check('At least one template has the toggle ON', $count > 0,
        $count . ' template(s) with attach_invoice_pdf=1');
}

// ── 3. Dompdf detection ─────────────────────────────────────────────────────
$candidates = [
    __DIR__ . '/includes/dompdf/autoload.inc.php',
    __DIR__ . '/includes/dompdf/vendor/autoload.php',
    __DIR__ . '/vendor/autoload.php',
];
foreach (glob(__DIR__ . '/includes/dompdf*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (file_exists($dir . '/autoload.inc.php'))    $candidates[] = $dir . '/autoload.inc.php';
    if (file_exists($dir . '/vendor/autoload.php')) $candidates[] = $dir . '/vendor/autoload.php';
}
$dompdfAutoload = null;
foreach ($candidates as $c) { if (file_exists($c)) { $dompdfAutoload = $c; break; } }
check('Dompdf autoload file found', $dompdfAutoload !== null,
    $dompdfAutoload ?: 'Searched: ' . implode("\n          ", $candidates));

if ($dompdfAutoload) {
    require_once $dompdfAutoload;
    check('Dompdf\\Dompdf class loads', class_exists('Dompdf\\Dompdf'));
}

// ── 4. Filesystem ───────────────────────────────────────────────────────────
$uploadDir = __DIR__ . '/uploads/email_attachments/';
$dirExists = is_dir($uploadDir);
check('uploads/email_attachments/ directory exists', $dirExists, $uploadDir);
check('uploads/email_attachments/ is writable', $dirExists && is_writable($uploadDir));

// ── 5. End-to-end PDF generation for a real lead ───────────────────────────
$leadId = (int) ($_GET['lead'] ?? 0);
if (!$leadId) {
    $leadId = (int) $db->query("SELECT id FROM leads WHERE archived=0 OR archived IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
}
if ($leadId) {
    require_once __DIR__ . '/includes/invoice_pdf.php';
    $r = generateInvoicePdf($db, $leadId);
    check('End-to-end PDF generation for lead #' . $leadId, !empty($r['ok']),
        $r['ok']
            ? 'Wrote ' . $r['filename'] . ' (' . (file_exists($r['path']) ? filesize($r['path']) : '?') . ' bytes) — ' .
              '<a href="uploads/email_attachments/' . htmlspecialchars($r['filename']) . '" target="_blank">open</a>'
            : ($r['error'] ?? 'unknown error'));
}
?>
</table>
</div>

<p style="margin-top:18px;font-size:12px;color:#64748b;max-width:900px">
Append <code>?lead=ID</code> to test PDF generation for a specific lead.<br>
Once everything is green, delete this file from the server (<code>App/crm/invoice_pdf_diag.php</code>).
</p>

<?php renderFooter(); ?>

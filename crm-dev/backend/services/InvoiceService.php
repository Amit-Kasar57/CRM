<?php
/**
 * InvoiceService.php
 * Handles backend logic for invoice PDF generation and diagnostics.
 */

/**
 * Performs diagnostic checks for invoice PDF generation.
 * @return array
 */
function runInvoiceDiagnostics(): array
{
    $db = getDB();
    $results = [];

    // 1. Settings table + saved template
    $settingsExists = (bool) $db->query("SHOW TABLES LIKE 'crm_settings'")->fetch();
    $results['settings_table'] = [
        'ok' => $settingsExists,
        'detail' => $settingsExists ? '' : 'Visit Settings → Invoice Template once to auto-create it.'
    ];

    $tpl = '';
    if ($settingsExists) {
        $stmt = $db->prepare("SELECT setting_value FROM crm_settings WHERE setting_key='invoice_template_html' LIMIT 1");
        $stmt->execute();
        $tpl = (string) $stmt->fetchColumn();
    }
    $results['invoice_template'] = [
        'ok' => $tpl !== '',
        'detail' => $tpl !== '' ? strlen($tpl) . ' chars' : 'Go to Settings → Invoice Template, click Load Default Template, then Save.'
    ];

    // 2. email_templates.attach_invoice_pdf column
    $colExists = (bool) $db->query("SHOW COLUMNS FROM `email_templates` LIKE 'attach_invoice_pdf'")->fetch();
    $results['column_exists'] = [
        'ok' => $colExists,
        'detail' => $colExists ? '' : 'Visit email_templates.php once to run the migration.'
    ];

    if ($colExists) {
        $count = (int) $db->query("SELECT COUNT(*) FROM email_templates WHERE attach_invoice_pdf=1")->fetchColumn();
        $results['toggle_on'] = [
            'ok' => $count > 0,
            'detail' => $count . ' template(s) with attach_invoice_pdf=1'
        ];
    }

    // 3. Dompdf detection
    $candidates = [
        dirname(__DIR__) . '/includes/dompdf/autoload.inc.php',
        dirname(__DIR__) . '/includes/dompdf/vendor/autoload.php',
        dirname(__DIR__) . '/vendor/autoload.php',
    ];
    foreach (glob(dirname(__DIR__) . '/includes/dompdf*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (file_exists($dir . '/autoload.inc.php'))    $candidates[] = $dir . '/autoload.inc.php';
        if (file_exists($dir . '/vendor/autoload.php')) $candidates[] = $dir . '/vendor/autoload.php';
    }
    $dompdfAutoload = null;
    foreach ($candidates as $c) { if (file_exists($c)) { $dompdfAutoload = $c; break; } }
    
    $results['dompdf_autoload'] = [
        'ok' => $dompdfAutoload !== null,
        'detail' => $dompdfAutoload ?: 'Searched candidates in backend/includes/dompdf'
    ];

    if ($dompdfAutoload) {
        require_once $dompdfAutoload;
        $results['dompdf_class'] = [
            'ok' => class_exists('Dompdf\\Dompdf'),
            'detail' => ''
        ];
    }

    // 4. Filesystem
    $uploadDir = dirname(__DIR__) . '/uploads/email_attachments/';
    $dirExists = is_dir($uploadDir);
    $results['upload_dir'] = [
        'ok' => $dirExists,
        'detail' => $uploadDir
    ];
    $results['upload_writable'] = [
        'ok' => $dirExists && is_writable($uploadDir),
        'detail' => ''
    ];

    return $results;
}

/**
 * Test PDF generation for a lead.
 * @param int $leadId
 * @return array
 */
function testLeadPdfGeneration(int $leadId): array
{
    $db = getDB();
    if (!$leadId) {
        $leadId = (int) $db->query("SELECT id FROM leads WHERE archived=0 OR archived IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
    }
    
    if (!$leadId) return ['ok' => false, 'error' => 'No lead found to test.'];

    require_once dirname(__DIR__) . '/includes/invoice_pdf.php';
    return generateInvoicePdf($db, $leadId);
}

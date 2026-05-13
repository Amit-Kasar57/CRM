<?php
// ── CRM DIAGNOSTIC — upload to /crm/ and visit it, then DELETE after fixing ──
ob_start();
http_response_code(200); // Force 200 so server doesn't swallow output
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

function dbg($label, $ok, $detail = '') {
    $color = $ok ? '#166534' : '#991b1b';
    $bg    = $ok ? '#f0fdf4' : '#fef2f2';
    $icon  = $ok ? '✅' : '❌';
    echo "<div style='font-family:monospace;padding:10px 16px;margin:6px 0;background:{$bg};border-radius:6px;color:{$color}'>";
    echo "<strong>{$icon} {$label}</strong>";
    if ($detail) echo "<br><span style='font-size:12px'>" . htmlspecialchars($detail) . "</span>";
    echo "</div>";
}

echo "<!DOCTYPE html><html><body style='font-family:sans-serif;max-width:860px;margin:40px auto;padding:0 20px'>";
echo "<h2 style='color:#0f172a'>CRM Diagnostic</h2>";

// ── 1. PHP version ────────────────────────────────────────────────────────
dbg('PHP Version: ' . PHP_VERSION, true);

// ── 2. Can we load config.php? ───────────────────────────────────────────
try {
    require_once __DIR__ . '/config.php';
    dbg('config.php loaded', true);
} catch (Throwable $e) {
    dbg('config.php FAILED', false, $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    echo "</body></html>"; exit;
}

// ── 3. DB connection ─────────────────────────────────────────────────────
try {
    $db = getDB();
    dbg('Database connected', true);
} catch (Throwable $e) {
    dbg('Database FAILED', false, $e->getMessage());
    echo "</body></html>"; exit;
}

// ── 4. leads table ───────────────────────────────────────────────────────
try {
    $r = $db->query("SELECT COUNT(*) FROM leads")->fetchColumn();
    dbg("leads table exists ({$r} rows)", true);
} catch (Throwable $e) {
    dbg('leads table FAILED', false, $e->getMessage());
}

// ── 5. appointments table ────────────────────────────────────────────────
try {
    $r = $db->query("SELECT COUNT(*) FROM appointments")->fetchColumn();
    dbg("appointments table exists ({$r} rows)", true);
} catch (Throwable $e) {
    dbg('appointments table FAILED', false, $e->getMessage());
}

// ── 6. appointments columns ──────────────────────────────────────────────
try {
    $cols = $db->query("SHOW COLUMNS FROM appointments")->fetchAll(PDO::FETCH_COLUMN);
    dbg('appointments columns: ' . implode(', ', $cols), true);
    $hasArchived = in_array('archived', $cols);
    dbg('appointments.archived column ' . ($hasArchived ? 'EXISTS' : 'MISSING'), $hasArchived,
        $hasArchived ? '' : 'The archived filter will fail without this column');
    $hasUpdatedAt = in_array('updated_at', $cols);
    dbg('appointments.updated_at column ' . ($hasUpdatedAt ? 'EXISTS' : 'MISSING'), $hasUpdatedAt);
} catch (Throwable $e) {
    dbg('SHOW COLUMNS FAILED', false, $e->getMessage());
}

// ── 7. Query used in lead_view.php (with archived filter) ────────────────
$testLeadId = (int)($_GET['lead_id'] ?? 1);
try {
    $stmt = $db->prepare("
        SELECT a.*, c.name AS course_name_db, c.location AS location_db, c.course_type AS course_type_default
        FROM appointments a
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE a.lead_id = ? AND (a.archived IS NULL OR a.archived = 0)
        ORDER BY a.appointment_date DESC, a.created_at DESC
    ");
    $stmt->execute([$testLeadId]);
    $rows = $stmt->fetchAll();
    dbg("Appointments query (with archived filter) OK — {$testLeadId} rows for lead_id={$testLeadId}", true);
} catch (Throwable $e) {
    dbg('Appointments query WITH archived filter FAILED', false, $e->getMessage());
}

// ── 8. Query without archived filter (original) ──────────────────────────
try {
    $stmt = $db->prepare("
        SELECT a.*, c.name AS course_name_db, c.location AS location_db, c.course_type AS course_type_default
        FROM appointments a
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE a.lead_id = ?
        ORDER BY a.appointment_date DESC, a.created_at DESC
    ");
    $stmt->execute([$testLeadId]);
    $rows2 = $stmt->fetchAll();
    dbg("Appointments query (no filter) OK — " . count($rows2) . " rows for lead_id={$testLeadId}", true);
} catch (Throwable $e) {
    dbg('Appointments query WITHOUT filter FAILED', false, $e->getMessage());
}

// ── 9. layout.php load ───────────────────────────────────────────────────
try {
    // We don't call requireLogin() — just check the file is parseable
    $src = file_get_contents(__DIR__ . '/includes/layout.php');
    dbg('includes/layout.php readable (' . strlen($src) . ' bytes)', true);
} catch (Throwable $e) {
    dbg('includes/layout.php FAILED', false, $e->getMessage());
}

// ── 10. lead_view.php parse check ────────────────────────────────────────
$lvFile = __DIR__ . '/lead_view.php';
$output = shell_exec('php -l ' . escapeshellarg($lvFile) . ' 2>&1');
if ($output !== null) {
    $ok = strpos($output, 'No syntax errors') !== false;
    echo "<div style='font-family:monospace;padding:10px 16px;margin:6px 0;background:" . ($ok ? '#f0fdf4' : '#fef2f2') . ";border-radius:6px'>";
    echo "<strong>" . ($ok ? '✅' : '❌') . " lead_view.php syntax check</strong><br>";
    echo "<pre style='margin:8px 0 0;font-size:12px;white-space:pre-wrap'>" . htmlspecialchars($output) . "</pre>";
    echo "</div>";
} else {
    dbg('shell_exec not available — trying tokenizer fallback', true);
}

// ── 11. Tokenizer fallback — find the bad line ───────────────────────────
$src = file_get_contents($lvFile);
$tokens = @token_get_all($src, TOKEN_PARSE);
$lastErr = error_get_last();
if ($lastErr && strpos($lastErr['message'], 'syntax') !== false) {
    echo "<div style='font-family:monospace;padding:10px 16px;margin:6px 0;background:#fef2f2;border-radius:6px;color:#991b1b'>";
    echo "<strong>❌ Tokenizer found syntax error:</strong><br>";
    echo "<pre style='margin:8px 0 0;font-size:12px'>" . htmlspecialchars($lastErr['message']) . " on line " . $lastErr['line'] . "</pre>";
    // Show 5 lines around the error
    $lines = explode("\n", $src);
    $errLine = $lastErr['line'];
    echo "<pre style='margin:8px 0 0;font-size:11px;background:#fff;padding:8px;border-radius:4px'>";
    for ($i = max(0, $errLine - 4); $i < min(count($lines), $errLine + 2); $i++) {
        $marker = ($i + 1 === $errLine) ? '>>> ' : '    ';
        echo htmlspecialchars($marker . ($i + 1) . ': ' . $lines[$i]) . "\n";
    }
    echo "</pre></div>";
} else {
    dbg('Tokenizer: no syntax error detected', true);
}

echo "<p style='margin-top:24px;color:#64748b;font-size:13px'>Add <code>?lead_id=374</code> to test with a specific lead ID.</p>";
echo "</body></html>";

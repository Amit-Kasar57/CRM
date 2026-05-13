<?php
/**
 * Brevo SMS delivery webhook endpoint.
 * Future-ready stub — wire up when delivery callbacks are available.
 *
 * Configure in Brevo: Settings → Webhooks → Transactional SMS → this URL
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../modules/sms/SmsWebhookService.php';

// Validate request method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}

// Parse payload
$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true) ?: [];

// Log all inbound payloads for debugging
$logDir = __DIR__ . '/../logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
@file_put_contents(
    $logDir . '/sms_webhook.log',
    date('Y-m-d H:i:s') . ' ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND | LOCK_EX
);

try {
    $db  = getDB();
    $svc = new SmsWebhookService($db);
    $svc->handle($payload);
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    error_log('[sms_webhook] ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Internal error']);
}

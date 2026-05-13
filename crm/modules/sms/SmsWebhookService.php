<?php
/**
 * Future-ready stub for Brevo SMS delivery callbacks.
 * Wire up once Brevo supports per-message delivery webhooks.
 */

class SmsWebhookService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Handle an inbound delivery receipt payload from Brevo.
     * When implemented: parse status, update sms_queue.status and provider_message_id.
     */
    public function handle(array $payload): void
    {
        error_log('[SmsWebhook] Received payload: ' . json_encode($payload));
        // TODO: map Brevo delivery statuses to sms_queue status and update record
    }
}

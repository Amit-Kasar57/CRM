<?php
/**
 * Brevo Transactional SMS provider adapter.
 * Responsibilities: send SMS, normalise API response, handle provider errors.
 * No queue logic, no template logic — transport only.
 */

class SmsService
{
    private string $apiKey;
    private string $defaultSender;

    public function __construct()
    {
        $this->apiKey        = defined('BREVO_SMS_API_KEY') ? BREVO_SMS_API_KEY : '';
        $this->defaultSender = defined('BREVO_SMS_SENDER') ? BREVO_SMS_SENDER : 'ExcelHear';
    }

    /**
     * @return array{success: bool, error: string, message_id: string}
     */
    public function send(string $phone, string $message, string $sender = ''): array
    {
        if (empty($this->apiKey)) {
            return ['success' => false, 'error' => 'Brevo API key not configured (BREVO_SMS_API_KEY in config.php).', 'message_id' => ''];
        }

        $phone = trim($phone);
        if (empty($phone)) {
            return ['success' => false, 'error' => 'Phone number is empty.', 'message_id' => ''];
        }

        if (empty(trim($message))) {
            return ['success' => false, 'error' => 'Message body is empty.', 'message_id' => ''];
        }

        $payload = json_encode([
            'sender'    => substr($sender ?: $this->defaultSender, 0, 11),
            'recipient' => $phone,
            'content'   => $message,
            'type'      => 'transactional',
        ]);

        $ch = curl_init('https://api.brevo.com/v3/transactionalSMS/sms');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                'api-key: ' . $this->apiKey,
                'content-type: application/json',
                'accept: application/json',
            ],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            return ['success' => false, 'error' => 'Network error: ' . $curlErr, 'message_id' => ''];
        }

        $data = json_decode($response, true) ?: [];

        if ($httpCode === 200 || $httpCode === 201) {
            $msgId = isset($data['messageId']) ? (string)$data['messageId'] : ($data['reference'] ?? '');
            return ['success' => true, 'error' => '', 'message_id' => $msgId];
        }

        // Validation errors (4xx): no retry. Rate limits / 5xx: retry.
        $errMsg = $data['message'] ?? $data['error'] ?? ('HTTP ' . $httpCode . ': ' . substr($response, 0, 200));
        return ['success' => false, 'error' => $errMsg, 'message_id' => ''];
    }

    public function isConfigured(): bool
    {
        return !empty($this->apiKey);
    }
}

<?php
/**
 * Push notification helpers — sends via Expo Push Notifications service.
 *
 * Expo tokens look like: ExponentPushToken[xxxxxx]
 * FCM / APNs routing is handled by Expo on their side — no separate server key needed.
 *
 * All functions are fire-and-forget: errors are logged but never thrown,
 * so a notification failure never breaks the calling API response.
 */

/**
 * Notify all registered devices of a specific user.
 */
function push_notify_user(PDO $db, int $userId, string $title, string $body, array $data = []): void
{
    try {
        $stmt = $db->prepare("SELECT push_token FROM device_tokens WHERE user_id = ?");
        $stmt->execute([$userId]);
        $tokens = array_column($stmt->fetchAll(), 'push_token');
        _push_send_batch($tokens, $title, $body, $data);
    } catch (Throwable $e) {
        error_log('[PushNotify] push_notify_user error: ' . $e->getMessage());
    }
}

/**
 * Notify all registered devices of all active admin users.
 */
function push_notify_admins(PDO $db, string $title, string $body, array $data = []): void
{
    try {
        $stmt = $db->query("
            SELECT dt.push_token
            FROM   device_tokens dt
            JOIN   crm_users u ON u.id = dt.user_id
            WHERE  u.role = 'admin' AND u.is_active = 1
        ");
        $tokens = array_column($stmt->fetchAll(), 'push_token');
        _push_send_batch($tokens, $title, $body, $data);
    } catch (Throwable $e) {
        error_log('[PushNotify] push_notify_admins error: ' . $e->getMessage());
    }
}

/**
 * Notify all registered devices of all active users (admins + staff).
 */
function push_notify_all(PDO $db, string $title, string $body, array $data = []): void
{
    try {
        $stmt = $db->query("
            SELECT dt.push_token
            FROM   device_tokens dt
            JOIN   crm_users u ON u.id = dt.user_id
            WHERE  u.is_active = 1
        ");
        $tokens = array_column($stmt->fetchAll(), 'push_token');
        _push_send_batch($tokens, $title, $body, $data);
    } catch (Throwable $e) {
        error_log('[PushNotify] push_notify_all error: ' . $e->getMessage());
    }
}

/**
 * POST a batch of push messages to the Expo Push API.
 * Expo accepts up to 100 messages per request; larger sets are chunked automatically.
 */
function _push_send_batch(array $tokens, string $title, string $body, array $data = []): void
{
    if (empty($tokens) || !defined('EXPO_PUSH_URL') || !EXPO_PUSH_URL) return;

    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    if (defined('EXPO_ACCESS_TOKEN') && EXPO_ACCESS_TOKEN !== '') {
        $headers[] = 'Authorization: Bearer ' . EXPO_ACCESS_TOKEN;
    }

    foreach (array_chunk($tokens, 100) as $chunk) {
        $messages = array_map(fn($token) => [
            'to'    => $token,
            'title' => $title,
            'body'  => $body,
            'data'  => $data,
            'sound' => 'default',
        ], $chunk);

        $ch = curl_init(EXPO_PUSH_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($messages, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        $response = curl_exec($ch);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            error_log('[PushNotify] cURL error: ' . $curlErr);
        } elseif ($response) {
            $result = json_decode($response, true);
            if (!empty($result['errors'])) {
                error_log('[PushNotify] Expo errors: ' . json_encode($result['errors']));
            }
        }
    }
}

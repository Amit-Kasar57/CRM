<?php
/**
 * Brevo transactional API helpers.
 * Requires BREVO_SMS_API_KEY (xkeysib-...) constant to be defined in config.php.
 */

function brevo_api_get(string $endpoint, array $params = []): array
{
    if (!defined('BREVO_SMS_API_KEY') || !BREVO_SMS_API_KEY) {
        return ['_error' => 'BREVO_SMS_API_KEY not configured in config.php'];
    }

    $url = 'https://api.brevo.com/v3/' . ltrim($endpoint, '/');
    if ($params) $url .= '?' . http_build_query($params);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_HTTPHEADER     => [
                'api-key: ' . BREVO_SMS_API_KEY,
                'Accept: application/json',
            ],
        ]);
        $raw   = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($errno || $raw === false) {
            return ['_error' => 'Could not reach Brevo API (cURL error ' . $errno . ')'];
        }
    } else {
        $ctx = stream_context_create(['http' => [
            'method'        => 'GET',
            'header'        => "api-key: " . BREVO_SMS_API_KEY . "\r\nAccept: application/json\r\n",
            'timeout'       => 12,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            return ['_error' => 'Could not reach Brevo API'];
        }
    }

    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ['_error' => 'Non-JSON response from Brevo'];
    }
    if (isset($data['code'])) {
        return ['_error' => $data['message'] ?? ('Brevo API error: ' . $data['code'])];
    }

    return $data;
}

/**
 * Determine display status from a Brevo email events array.
 * Returns the highest-priority event as a [label, css-class] pair.
 */
function brevo_email_status(array $events): array
{
    $names = array_column($events, 'name');
    $checks = [
        'hard_bounces'  => ['Hard Bounce',  'pill-failed'],
        'invalid_email' => ['Invalid Email','pill-failed'],
        'spam'          => ['Spam',         'pill-failed'],
        'blocked'       => ['Blocked',      'pill-failed'],
        'soft_bounces'  => ['Soft Bounce',  'pill-bounce'],
        'unsubscribes'  => ['Unsubscribed', 'pill-muted'],
        'clicks'        => ['Clicked',      'pill-opened'],
        'opens'         => ['Opened',       'pill-opened'],
        'delivered'     => ['Delivered',    'pill-sent'],
        'requests'      => ['Sent',         'pill-processing'],
    ];
    foreach ($checks as $name => [$label, $cls]) {
        if (in_array($name, $names, true)) {
            return ['label' => $label, 'class' => $cls];
        }
    }
    return ['label' => 'Unknown', 'class' => 'pill-pending'];
}

/**
 * Return all event names in human-readable form for the events column.
 */
function brevo_email_events_html(array $events): string
{
    $map = [
        'requests'      => ['Sent',         '#64748b'],
        'delivered'     => ['Delivered',    '#16a34a'],
        'opens'         => ['Opened',       '#2563eb'],
        'clicks'        => ['Clicked',      '#0d9488'],
        'soft_bounces'  => ['Soft Bounce',  '#d97706'],
        'hard_bounces'  => ['Hard Bounce',  '#dc2626'],
        'invalid_email' => ['Invalid',      '#dc2626'],
        'spam'          => ['Spam',         '#dc2626'],
        'blocked'       => ['Blocked',      '#dc2626'],
        'unsubscribes'  => ['Unsubscribed', '#94a3b8'],
    ];
    $parts = [];
    foreach ($events as $ev) {
        $n = $ev['name'] ?? '';
        [$lbl, $col] = $map[$n] ?? [ucfirst(str_replace('_', ' ', $n)), '#64748b'];
        $parts[] = '<span style="font-size:10px;padding:1px 6px;border-radius:10px;background:' . $col . '20;color:' . $col . ';border:1px solid ' . $col . '40;white-space:nowrap">' . htmlspecialchars($lbl) . '</span>';
    }
    return implode(' ', $parts);
}

/**
 * Display status for a Brevo SMS event string.
 */
function brevo_sms_status(string $event): array
{
    return match ($event) {
        'delivered'    => ['label' => 'Delivered',   'class' => 'pill-sent'],
        'hard_bounces' => ['label' => 'Hard Bounce', 'class' => 'pill-failed'],
        'soft_bounces' => ['label' => 'Soft Bounce', 'class' => 'pill-bounce'],
        'rejected'     => ['label' => 'Rejected',    'class' => 'pill-failed'],
        'requests'     => ['label' => 'Sent',        'class' => 'pill-processing'],
        default        => ['label' => ucfirst(str_replace('_', ' ', $event)), 'class' => 'pill-pending'],
    };
}

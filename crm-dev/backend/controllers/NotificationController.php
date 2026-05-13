<?php
/**
 * Push notification handlers: register_device, unregister_device
 */

function handle_register_device(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $pushToken  = s($b['push_token']  ?? '');
    $platform   = s($b['platform']   ?? 'android');
    $deviceName = s($b['device_name'] ?? '');

    if (!$pushToken) respond(false, 'push_token is required.', [], 400, 'ERR_VALIDATION');

    $validPlatforms = ['ios', 'android', 'web'];
    if (!in_array($platform, $validPlatforms, true)) $platform = 'android';

    $db->prepare("
        INSERT INTO device_tokens (user_id, platform, push_token, device_name)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            platform    = VALUES(platform),
            device_name = VALUES(device_name),
            updated_at  = CURRENT_TIMESTAMP
    ")->execute([$claims['uid'], $platform, $pushToken, $deviceName ?: null]);

    respond(true, 'Device registered.');
}

function handle_unregister_device(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    $claims = auth_required();
    $db     = getDB();
    $b      = body();

    $pushToken = s($b['push_token'] ?? '');
    if (!$pushToken) respond(false, 'push_token is required.', [], 400, 'ERR_VALIDATION');

    $db->prepare("DELETE FROM device_tokens WHERE user_id = ? AND push_token = ?")
       ->execute([$claims['uid'], $pushToken]);

    respond(true, 'Device unregistered.');
}

<?php
/**
 * Shared helpers for the EarWax CRM mobile REST API.
 * Required by mobile_api.php (router) and all controller files.
 * Do NOT require this in frontend/ files — it will conflict with session auth.
 */

// ── JWT ───────────────────────────────────────────────────────────────────────

function b64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function jwt_create(array $payload): string
{
    $h   = b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $p   = b64url(json_encode($payload));
    $sig = b64url(hash_hmac('sha256', "$h.$p", MOBILE_JWT_SECRET, true));
    return "$h.$p.$sig";
}

function jwt_verify(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$h, $p, $sig] = $parts;
    $expected = b64url(hash_hmac('sha256', "$h.$p", MOBILE_JWT_SECRET, true));
    if (!hash_equals($expected, $sig)) return null;
    $data = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
    if (!is_array($data) || ($data['exp'] ?? 0) < time()) return null;
    return $data;
}

// ── Response ──────────────────────────────────────────────────────────────────

/**
 * Send a JSON response and exit.
 *
 * On failure, an `error_code` string is included in the payload so the mobile
 * client can branch on it rather than parsing the human-readable `message`.
 *
 * Standard error codes:
 *   ERR_AUTH        — invalid / expired token or bad credentials
 *   ERR_FORBIDDEN   — authenticated but insufficient role
 *   ERR_NOT_FOUND   — resource does not exist
 *   ERR_VALIDATION  — missing or invalid input field
 *   ERR_CONFLICT    — uniqueness constraint violated (e.g. duplicate username)
 *   ERR_METHOD      — wrong HTTP method for this action
 *   ERR_VERSION     — unsupported API version
 *   ERR_RATE_LIMIT  — too many requests
 *   ERR_DB          — database error
 *   ERR_SERVER      — unexpected server error
 */
function respond(bool $ok, string $msg, array $data = [], int $code = 200, string $errCode = ''): void
{
    http_response_code($code);
    $payload = ['success' => $ok, 'message' => $msg, 'data' => $data];
    if (!$ok) {
        $payload['error_code'] = $errCode ?: 'ERR_UNKNOWN';
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Auth ──────────────────────────────────────────────────────────────────────

function auth_required(): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token  = str_replace('Bearer ', '', $header);
    $claims = jwt_verify($token);
    if (!$claims) {
        respond(false, 'Unauthorised — invalid or expired token.', [], 401, 'ERR_AUTH');
    }
    $db   = getDB();
    $stmt = $db->prepare("SELECT token_version FROM crm_users WHERE id = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$claims['uid']]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['token_version'] !== (int)($claims['tv'] ?? 0)) {
        respond(false, 'Session expired. Please log in again.', [], 401, 'ERR_AUTH');
    }
    return $claims;
}

function admin_required(array $claims): void
{
    if (($claims['role'] ?? '') !== 'admin') {
        respond(false, 'Admin access required.', [], 403, 'ERR_FORBIDDEN');
    }
}

// ── Input ─────────────────────────────────────────────────────────────────────

function body(): array
{
    static $parsed = null;
    if ($parsed === null) {
        $raw    = file_get_contents('php://input');
        $parsed = json_decode($raw, true) ?? [];
    }
    return $parsed;
}

function s(string $v): string    { return trim($v); }
function iget(string $k): int    { return max(0, (int)($_GET[$k] ?? 0)); }
function sget(string $k): string { return trim($_GET[$k] ?? ''); }

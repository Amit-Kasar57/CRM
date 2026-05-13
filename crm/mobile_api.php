<?php
/**
 * EarWax CRM — Mobile REST API
 * JWT-authenticated endpoint for React Native (and any future mobile/web client).
 * Authentication is completely separate from the WooCommerce bridge (api.php).
 *
 * Usage:  POST/GET  https://yourcrm.com/crm/mobile_api.php?action=<action>
 * Auth:   Authorization: Bearer <token>   (all routes except login)
 *
 * Actions
 * ───────
 * POST  login                   username + password → JWT token
 * GET   me                      current user profile
 * GET   dashboard               summary stats
 * GET   leads                   paginated lead list  (filters: status, search, page)
 * GET   lead                    single lead + appointments + activity  (?id=)
 * POST  lead_create             create a new lead
 * POST  lead_update_status      update lead status  (id, status)
 * POST  lead_add_note           append note to lead  (id, note)
 * GET   appointments            appointment list  (filters: status, date_from, date_to, upcoming)
 * GET   appointment             single appointment detail  (?id=)
 * POST  appointment_update_status  update appointment status  (id, status)
 * GET   courses                 active course catalogue
 * GET   search                  search leads by name / email / phone  (?q=)
 * GET   stats                   revenue + lead counts by month (admin only)
 */

require_once __DIR__ . '/config.php';

// ── CORS & content type ───────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ── JWT secret — change this to a random 40+ char string in production ────────
// You can also move this into config.php as define('MOBILE_JWT_SECRET', '...');
define('MOBILE_JWT_SECRET', 'earwax-crm-mobile-jwt-secret-2026-change-me!!');
define('MOBILE_TOKEN_TTL',  86400 * 7); // 7 days

// ── Rate limiting (100 req / 60 s per IP) ────────────────────────────────────
(function () {
    $ip    = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $file  = sys_get_temp_dir() . '/mrl_' . md5($ip) . '.json';
    $limit = 100;
    $win   = 60;

    $rl = file_exists($file) ? (json_decode(file_get_contents($file), true) ?? []) : [];
    if (!isset($rl['ts']) || time() - $rl['ts'] >= $win) {
        $rl = ['ts' => time(), 'count' => 1];
    } else {
        $rl['count']++;
        if ($rl['count'] > $limit) {
            http_response_code(429);
            die(json_encode(['success' => false, 'message' => 'Rate limit exceeded. Try again shortly.']));
        }
    }
    file_put_contents($file, json_encode($rl));
})();

// ════════════════════════════════════════════════════════════════════════════
// JWT HELPERS
// ════════════════════════════════════════════════════════════════════════════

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

// ════════════════════════════════════════════════════════════════════════════
// REQUEST HELPERS
// ════════════════════════════════════════════════════════════════════════════

function respond(bool $ok, string $msg, array $data = [], int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function auth_required(): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token  = str_replace('Bearer ', '', $header);
    $claims = jwt_verify($token);
    if (!$claims) {
        respond(false, 'Unauthorised — invalid or expired token.', [], 401);
    }
    return $claims;
}

function admin_required(array $claims): void
{
    if (($claims['role'] ?? '') !== 'admin') {
        respond(false, 'Admin access required.', [], 403);
    }
}

function body(): array
{
    static $parsed = null;
    if ($parsed === null) {
        $raw    = file_get_contents('php://input');
        $parsed = json_decode($raw, true) ?? [];
    }
    return $parsed;
}

function s(string $v): string   { return trim($v); }
function iget(string $k): int   { return max(0, (int)($_GET[$k] ?? 0)); }
function sget(string $k): string { return trim($_GET[$k] ?? ''); }

// ════════════════════════════════════════════════════════════════════════════
// ROUTE DISPATCHER
// ════════════════════════════════════════════════════════════════════════════

$action = sget('action');
$method = $_SERVER['REQUEST_METHOD'];

try {
    switch ($action) {

        // ── POST login ───────────────────────────────────────────────────────
        case 'login':
            if ($method !== 'POST') respond(false, 'POST required.', [], 405);

            $b        = body();
            $username = s($b['username'] ?? '');
            $password = $b['password'] ?? '';

            if (!$username || !$password) {
                respond(false, 'Username and password are required.', [], 400);
            }

            $db   = getDB();
            $stmt = $db->prepare("SELECT id, username, password_hash, full_name, email, role, is_active
                                   FROM crm_users WHERE username = ? LIMIT 1");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if (!$user || !$user['is_active'] || !password_verify($password, $user['password_hash'])) {
                error_log('[MobileAPI] Failed login attempt for username: ' . $username);
                respond(false, 'Invalid username or password.', [], 401);
            }

            // Update last_login
            $db->prepare("UPDATE crm_users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);

            $token = jwt_create([
                'uid'  => (int) $user['id'],
                'role' => $user['role'],
                'iat'  => time(),
                'exp'  => time() + MOBILE_TOKEN_TTL,
            ]);

            respond(true, 'Login successful.', [
                'token'      => $token,
                'expires_in' => MOBILE_TOKEN_TTL,
                'user'       => [
                    'id'        => (int) $user['id'],
                    'username'  => $user['username'],
                    'full_name' => $user['full_name'],
                    'email'     => $user['email'],
                    'role'      => $user['role'],
                ],
            ]);

        // ── GET me ───────────────────────────────────────────────────────────
        case 'me':
            $claims = auth_required();
            $db     = getDB();
            $stmt   = $db->prepare("SELECT id, username, full_name, email, role, last_login
                                     FROM crm_users WHERE id = ? LIMIT 1");
            $stmt->execute([$claims['uid']]);
            $user = $stmt->fetch();
            if (!$user) respond(false, 'User not found.', [], 404);
            respond(true, 'OK', ['user' => $user]);

        // ── GET dashboard ────────────────────────────────────────────────────
        case 'dashboard':
            $claims = auth_required();
            $db     = getDB();
            $isAdmin = ($claims['role'] ?? '') === 'admin';

            $totalLeads   = (int) $db->query("SELECT COUNT(*) FROM leads WHERE archived = 0")->fetchColumn();
            $enrolled     = (int) $db->query("SELECT COUNT(*) FROM leads WHERE status = 'enrolled'")->fetchColumn();
            $newToday     = (int) $db->query("SELECT COUNT(*) FROM leads WHERE DATE(created_at) = CURDATE()")->fetchColumn();
            $upcomingAppt = (int) $db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date >= CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();
            $todayAppt    = (int) $db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();

            $stats = [
                'total_leads'      => $totalLeads,
                'enrolled'         => $enrolled,
                'new_today'        => $newToday,
                'upcoming_appointments' => $upcomingAppt,
                'today_appointments'    => $todayAppt,
            ];

            if ($isAdmin) {
                $stats['total_revenue'] = (float) $db->query(
                    "SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded')"
                )->fetchColumn();
                $stats['month_revenue'] = (float) $db->query(
                    "SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded')
                     AND MONTH(payment_date)=MONTH(NOW()) AND YEAR(payment_date)=YEAR(NOW())"
                )->fetchColumn();
            }

            // Upcoming 5 appointments
            $upcoming = $db->query("
                SELECT a.id, a.appointment_date, a.appointment_time, a.status,
                       CONCAT(l.first_name,' ',l.last_name) AS student_name, l.phone,
                       COALESCE(a.woo_product_name, c.name) AS course_name,
                       a.training_location
                FROM   appointments a
                JOIN   leads   l ON l.id = a.lead_id
                LEFT   JOIN courses c ON c.id = a.course_id
                WHERE  a.appointment_date >= CURDATE()
                   AND a.status NOT IN ('cancelled','refunded')
                ORDER  BY a.appointment_date ASC, a.appointment_time ASC
                LIMIT  5
            ")->fetchAll();

            // Recent 5 leads
            $recentLeads = $db->query("
                SELECT id, first_name, last_name, email, phone, status, source, created_at
                FROM   leads
                WHERE  archived = 0
                ORDER  BY created_at DESC
                LIMIT  5
            ")->fetchAll();

            respond(true, 'OK', [
                'stats'        => $stats,
                'upcoming'     => $upcoming,
                'recent_leads' => $recentLeads,
            ]);

        // ── GET leads ────────────────────────────────────────────────────────
        case 'leads':
            $claims  = auth_required();
            $db      = getDB();
            $page    = max(1, iget('page') ?: 1);
            $perPage = 20;
            $offset  = ($page - 1) * $perPage;
            $status  = sget('status');
            $search  = sget('search');
            $sort    = in_array(sget('sort'), ['created_at', 'lead_date', 'first_name', 'status']) ? sget('sort') : 'created_at';
            $dir     = sget('dir') === 'asc' ? 'ASC' : 'DESC';

            $where  = ['l.archived = 0'];
            $params = [];

            if ($status) {
                $where[]  = 'l.status = ?';
                $params[] = $status;
            }
            if ($search) {
                $where[]  = '(l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ?)';
                $like     = '%' . $search . '%';
                array_push($params, $like, $like, $like, $like);
            }

            $w     = implode(' AND ', $where);
            $total = (int) $db->prepare("SELECT COUNT(*) FROM leads l WHERE {$w}")->execute($params) ? 0 : 0;
            $cs    = $db->prepare("SELECT COUNT(*) FROM leads l WHERE {$w}");
            $cs->execute($params);
            $total = (int) $cs->fetchColumn();

            $stmt = $db->prepare("
                SELECT l.id, l.first_name, l.last_name, l.email, l.phone,
                       l.status, l.source, l.gender, l.qualification,
                       l.city, l.postcode, l.created_at, l.lead_date,
                       (SELECT COUNT(*) FROM appointments a WHERE a.lead_id = l.id AND a.archived = 0) AS appointment_count
                FROM   leads l
                WHERE  {$w}
                ORDER  BY l.{$sort} {$dir}
                LIMIT  {$perPage} OFFSET {$offset}
            ");
            $stmt->execute($params);
            $leads = $stmt->fetchAll();

            respond(true, 'OK', [
                'leads'       => $leads,
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
            ]);

        // ── GET lead ─────────────────────────────────────────────────────────
        case 'lead':
            $claims = auth_required();
            $db     = getDB();
            $id     = iget('id');
            if (!$id) respond(false, 'id is required.', [], 400);

            $stmt = $db->prepare("SELECT * FROM leads WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $lead = $stmt->fetch();
            if (!$lead) respond(false, 'Lead not found.', [], 404);

            // Appointments
            $aStmt = $db->prepare("
                SELECT a.*, COALESCE(a.woo_product_name, c.name) AS course_name
                FROM   appointments a
                LEFT   JOIN courses c ON c.id = a.course_id
                WHERE  a.lead_id = ?
                ORDER  BY a.appointment_date DESC
            ");
            $aStmt->execute([$id]);
            $appointments = $aStmt->fetchAll();

            // Activity log (last 30 entries)
            $lStmt = $db->prepare("
                SELECT action, description, created_by, created_at
                FROM   activity_log
                WHERE  lead_id = ?
                ORDER  BY created_at DESC
                LIMIT  30
            ");
            $lStmt->execute([$id]);
            $activity = $lStmt->fetchAll();

            respond(true, 'OK', [
                'lead'         => $lead,
                'appointments' => $appointments,
                'activity'     => $activity,
            ]);

        // ── POST lead_create ─────────────────────────────────────────────────
        case 'lead_create':
            if ($method !== 'POST') respond(false, 'POST required.', [], 405);
            $claims = auth_required();
            $db     = getDB();
            $b      = body();

            $email = strtolower(s($b['email'] ?? ''));
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                respond(false, 'A valid email address is required.', [], 400);
            }
            if (empty($b['first_name'])) {
                respond(false, 'first_name is required.', [], 400);
            }

            $validStatuses = ['new','enrolled','not_interested','planned_later','no_answer','refunded','closed'];
            $status        = in_array($b['status'] ?? '', $validStatuses, true) ? $b['status'] : 'new';

            $db->prepare("
                INSERT INTO leads
                    (first_name, last_name, email, phone, gender, qualification,
                     address_line1, city, postcode, country, status, source, notes, lead_date)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(NULLIF(?,''), CURDATE()))
            ")->execute([
                s($b['first_name']),
                s($b['last_name']  ?? ''),
                $email,
                s($b['phone']      ?? ''),
                $b['gender']       ?? null,
                s($b['qualification'] ?? ''),
                s($b['address_line1'] ?? ''),
                s($b['city']       ?? ''),
                s($b['postcode']   ?? ''),
                s($b['country']    ?? 'United Kingdom'),
                $status,
                s($b['source']     ?? 'Mobile App'),
                s($b['notes']      ?? ''),
                s($b['lead_date']  ?? ''),
            ]);

            $leadId = (int) $db->lastInsertId();

            // Log
            $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
               ->execute([$leadId, 'Lead Created', 'Lead created via mobile app.', 'Mobile App']);

            respond(true, 'Lead created.', ['lead_id' => $leadId], 201);

        // ── POST lead_update_status ──────────────────────────────────────────
        case 'lead_update_status':
            if ($method !== 'POST') respond(false, 'POST required.', [], 405);
            $claims = auth_required();
            $db     = getDB();
            $b      = body();

            $id     = (int) ($b['id'] ?? 0);
            $status = s($b['status'] ?? '');
            $validStatuses = ['new','enrolled','not_interested','planned_later','no_answer','refunded','closed'];

            if (!$id)                                     respond(false, 'id is required.', [], 400);
            if (!in_array($status, $validStatuses, true)) respond(false, 'Invalid status value.', [], 400);

            $stmt = $db->prepare("SELECT id, status FROM leads WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $lead = $stmt->fetch();
            if (!$lead) respond(false, 'Lead not found.', [], 404);

            $db->prepare("UPDATE leads SET status = ?, updated_at = NOW() WHERE id = ?")
               ->execute([$status, $id]);

            $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
               ->execute([$id, 'Status Updated',
                   "Status changed from {$lead['status']} to {$status}.",
                   'Mobile App']);

            if ($lead['status'] !== $status) {
                require_once __DIR__ . '/includes/email_trigger.php';
                triggerEmailsOnLeadStatusChange($db, $id, $status);
                require_once __DIR__ . '/includes/sms_trigger.php';
                triggerSmsOnLeadStatusChange($db, $id, $status);
            }

            respond(true, 'Status updated.');

        // ── POST lead_add_note ───────────────────────────────────────────────
        case 'lead_add_note':
            if ($method !== 'POST') respond(false, 'POST required.', [], 405);
            $claims = auth_required();
            $db     = getDB();
            $b      = body();

            $id   = (int) ($b['id'] ?? 0);
            $note = s($b['note'] ?? '');
            if (!$id)   respond(false, 'id is required.', [], 400);
            if (!$note) respond(false, 'note cannot be empty.', [], 400);

            $stmt = $db->prepare("SELECT id, notes FROM leads WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $lead = $stmt->fetch();
            if (!$lead) respond(false, 'Lead not found.', [], 404);

            $timestamp   = date('d M Y g:i A');
            $updatedNote = trim($lead['notes'] . "\n\n[{$timestamp}] " . $note);

            $db->prepare("UPDATE leads SET notes = ?, updated_at = NOW() WHERE id = ?")
               ->execute([$updatedNote, $id]);

            $db->prepare("INSERT INTO activity_log (lead_id, action, description, created_by) VALUES (?,?,?,?)")
               ->execute([$id, 'Note Added', $note, 'Mobile App']);

            respond(true, 'Note added.');

        // ── GET appointments ─────────────────────────────────────────────────
        case 'appointments':
            $claims   = auth_required();
            $db       = getDB();
            $page     = max(1, iget('page') ?: 1);
            $perPage  = 20;
            $offset   = ($page - 1) * $perPage;
            $status   = sget('status');
            $dateFrom = sget('date_from');
            $dateTo   = sget('date_to');
            $upcoming = !empty($_GET['upcoming']);

            $where  = ['a.archived = 0'];
            $params = [];

            if ($upcoming) {
                $where[] = "a.appointment_date >= CURDATE() AND a.status NOT IN ('cancelled','refunded')";
            }
            if ($status) {
                $where[]  = 'a.status = ?';
                $params[] = $status;
            }
            if ($dateFrom) {
                $where[]  = 'a.appointment_date >= ?';
                $params[] = $dateFrom;
            }
            if ($dateTo) {
                $where[]  = 'a.appointment_date <= ?';
                $params[] = $dateTo;
            }

            $w = implode(' AND ', $where);

            $cs = $db->prepare("SELECT COUNT(*) FROM appointments a WHERE {$w}");
            $cs->execute($params);
            $total = (int) $cs->fetchColumn();

            $stmt = $db->prepare("
                SELECT a.id, a.appointment_date, a.appointment_time, a.status,
                       a.amount_paid, a.payment_method, a.training_location,
                       a.course_type, a.duration, a.appointment_ref,
                       COALESCE(a.woo_product_name, c.name) AS course_name,
                       l.id AS lead_id,
                       CONCAT(l.first_name,' ',l.last_name) AS student_name,
                       l.email AS student_email, l.phone AS student_phone
                FROM   appointments a
                JOIN   leads   l ON l.id = a.lead_id
                LEFT   JOIN courses c ON c.id = a.course_id
                WHERE  {$w}
                ORDER  BY a.appointment_date ASC, a.appointment_time ASC
                LIMIT  {$perPage} OFFSET {$offset}
            ");
            $stmt->execute($params);
            $appointments = $stmt->fetchAll();

            respond(true, 'OK', [
                'appointments' => $appointments,
                'total'        => $total,
                'page'         => $page,
                'per_page'     => $perPage,
                'total_pages'  => (int) ceil($total / $perPage),
            ]);

        // ── GET appointment ──────────────────────────────────────────────────
        case 'appointment':
            $claims = auth_required();
            $db     = getDB();
            $id     = iget('id');
            if (!$id) respond(false, 'id is required.', [], 400);

            $stmt = $db->prepare("
                SELECT a.*,
                       COALESCE(a.woo_product_name, c.name)     AS course_name,
                       c.location                                AS course_location,
                       l.first_name, l.last_name, l.email, l.phone,
                       l.gender, l.qualification, l.id           AS lead_id
                FROM   appointments a
                JOIN   leads   l ON l.id = a.lead_id
                LEFT   JOIN courses c ON c.id = a.course_id
                WHERE  a.id = ?
                LIMIT  1
            ");
            $stmt->execute([$id]);
            $appt = $stmt->fetch();
            if (!$appt) respond(false, 'Appointment not found.', [], 404);

            // Activity for this appointment
            $lStmt = $db->prepare("
                SELECT action, description, created_by, created_at
                FROM   activity_log
                WHERE  appointment_id = ?
                ORDER  BY created_at DESC
                LIMIT  20
            ");
            $lStmt->execute([$id]);
            $activity = $lStmt->fetchAll();

            respond(true, 'OK', [
                'appointment' => $appt,
                'activity'    => $activity,
            ]);

        // ── POST appointment_update_status ───────────────────────────────────
        case 'appointment_update_status':
            if ($method !== 'POST') respond(false, 'POST required.', [], 405);
            $claims = auth_required();
            $db     = getDB();
            $b      = body();

            $id     = (int) ($b['id'] ?? 0);
            $status = s($b['status'] ?? '');
            $validStatuses = ['pending','paid','confirmed','attended','cancelled','refunded','no-show'];

            if (!$id)                                     respond(false, 'id is required.', [], 400);
            if (!in_array($status, $validStatuses, true)) respond(false, 'Invalid status value.', [], 400);

            $stmt = $db->prepare("SELECT id, status, lead_id FROM appointments WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $appt = $stmt->fetch();
            if (!$appt) respond(false, 'Appointment not found.', [], 404);

            $db->prepare("UPDATE appointments SET status = ?, status_changed_at = NOW(), updated_at = NOW() WHERE id = ?")
               ->execute([$status, $id]);

            $db->prepare("INSERT INTO activity_log (lead_id, appointment_id, action, description, created_by) VALUES (?,?,?,?,?)")
               ->execute([$appt['lead_id'], $id, 'Appointment Status Updated',
                   "Status changed from {$appt['status']} to {$status}.",
                   'Mobile App']);

            if ($appt['status'] !== $status) {
                require_once __DIR__ . '/includes/email_trigger.php';
                triggerEmailsOnStatusChange($db, $id, $status);
                require_once __DIR__ . '/includes/sms_trigger.php';
                triggerSmsOnStatusChange($db, $id, $status);
            }

            respond(true, 'Appointment status updated.');

        // ── GET courses ──────────────────────────────────────────────────────
        case 'courses':
            $claims  = auth_required();
            $db      = getDB();
            $courses = $db->query("
                SELECT id, name, location, course_type, price, duration, max_capacity, description
                FROM   courses
                WHERE  is_active = 1
                ORDER  BY name ASC
            ")->fetchAll();
            respond(true, 'OK', ['courses' => $courses]);

        // ── GET search ───────────────────────────────────────────────────────
        case 'search':
            $claims = auth_required();
            $db     = getDB();
            $q      = sget('q');

            if (strlen($q) < 2) respond(false, 'Search query must be at least 2 characters.', [], 400);

            $like   = '%' . $q . '%';
            $stmt   = $db->prepare("
                SELECT l.id, l.first_name, l.last_name, l.email, l.phone,
                       l.status, l.city, l.created_at,
                       (SELECT COUNT(*) FROM appointments a WHERE a.lead_id = l.id) AS appointment_count
                FROM   leads l
                WHERE  l.archived = 0
                   AND (l.first_name LIKE ? OR l.last_name LIKE ?
                        OR l.email LIKE ? OR l.phone LIKE ?
                        OR CONCAT(l.first_name,' ',l.last_name) LIKE ?)
                ORDER  BY l.created_at DESC
                LIMIT  30
            ");
            $stmt->execute([$like, $like, $like, $like, $like]);
            $results = $stmt->fetchAll();

            respond(true, 'OK', ['results' => $results, 'count' => count($results)]);

        // ── GET stats (admin only) ───────────────────────────────────────────
        case 'stats':
            $claims = auth_required();
            admin_required($claims);
            $db = getDB();

            // Revenue by month (last 6 months)
            $revenue = $db->query("
                SELECT DATE_FORMAT(payment_date,'%Y-%m') AS month,
                       COUNT(*) AS bookings,
                       COALESCE(SUM(amount_paid),0) AS revenue
                FROM   appointments
                WHERE  status NOT IN ('cancelled','refunded')
                  AND  payment_date >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
                GROUP  BY month
                ORDER  BY month ASC
            ")->fetchAll();

            // Lead status breakdown
            $leadBreakdown = $db->query("
                SELECT status, COUNT(*) AS count
                FROM   leads WHERE archived = 0
                GROUP  BY status
            ")->fetchAll();

            // Appointment status breakdown
            $apptBreakdown = $db->query("
                SELECT status, COUNT(*) AS count
                FROM   appointments
                GROUP  BY status
            ")->fetchAll();

            // Top sources
            $sources = $db->query("
                SELECT COALESCE(source,'Unknown') AS source, COUNT(*) AS count
                FROM   leads WHERE archived = 0
                GROUP  BY source
                ORDER  BY count DESC
                LIMIT  8
            ")->fetchAll();

            respond(true, 'OK', [
                'revenue_by_month'    => $revenue,
                'lead_breakdown'      => $leadBreakdown,
                'appointment_breakdown' => $apptBreakdown,
                'top_sources'         => $sources,
            ]);

        // ── Unknown action ───────────────────────────────────────────────────
        default:
            respond(false, $action ? "Unknown action: {$action}" : 'No action specified.', [], 404);
    }

} catch (PDOException $e) {
    error_log('[MobileAPI] DB error: ' . $e->getMessage());
    respond(false, 'Database error. Please try again.', [], 500);
} catch (Throwable $e) {
    error_log('[MobileAPI] Error: ' . $e->getMessage());
    respond(false, 'Server error. Please try again.', [], 500);
}

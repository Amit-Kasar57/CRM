<?php
/**
 * DashboardService.php
 * Handles all logic for the dashboard page.
 */

/**
 * Fetches all necessary data for the dashboard.
 * @return array
 */
function getDashboardData(): array
{
    $db = getDB();
    $data = [];

    // ── KPI stats ─────────────────────────────────────────────────────────────────
    $data['totalLeads']   = $db->query("SELECT COUNT(*) FROM leads WHERE archived IS NULL OR archived = 0")->fetchColumn();
    $data['enrolled']     = $db->query("SELECT COUNT(*) FROM leads WHERE status = 'enrolled'")->fetchColumn();
    $data['totalRevenue'] = $db->query("SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded')")->fetchColumn();
    $data['schedules']    = $db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date >= CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();
    $data['todayCount']   = $db->query("SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status NOT IN ('cancelled','refunded')")->fetchColumn();
    $data['monthRevenue'] = $db->query("SELECT COALESCE(SUM(amount_paid),0) FROM appointments WHERE status NOT IN ('cancelled','refunded') AND MONTH(payment_date)=MONTH(NOW()) AND YEAR(payment_date)=YEAR(NOW())")->fetchColumn();

    // ── Email automation stats ────────────────────────────────────────────────────
    $data['emailStats'] = ['pending' => 0, 'sent' => 0, 'failed' => 0, 'last_run' => null];
    try {
        $row = $db->query("
            SELECT
              COUNT(CASE WHEN status='pending' THEN 1 END) AS pending,
              COUNT(CASE WHEN status='sent'    THEN 1 END) AS sent,
              COUNT(CASE WHEN status='failed'  THEN 1 END) AS failed,
              MAX(sent_at) AS last_run
            FROM email_queue
        ")->fetch();
        if ($row) {
            $data['emailStats']['pending'] = (int)$row['pending'];
            $data['emailStats']['sent']    = (int)$row['sent'];
            $data['emailStats']['failed']  = (int)$row['failed'];
            if (!empty($row['last_run'])) {
                $data['emailStats']['last_run'] = date('d M Y, g:i A', strtotime($row['last_run']));
            }
        }
    } catch (Throwable $e) {}

    // ── SMS automation stats ──────────────────────────────────────────────────────
    $data['smsStats'] = ['pending' => 0, 'sent' => 0, 'failed' => 0, 'last_run' => null];
    try {
        $row = $db->query("
            SELECT
              COUNT(CASE WHEN status='pending' THEN 1 END) AS pending,
              COUNT(CASE WHEN status='sent'    THEN 1 END) AS sent,
              COUNT(CASE WHEN status='failed'  THEN 1 END) AS failed,
              MAX(sent_at) AS last_run
            FROM sms_queue
        ")->fetch();
        if ($row) {
            $data['smsStats']['pending'] = (int)$row['pending'];
            $data['smsStats']['sent']    = (int)$row['sent'];
            $data['smsStats']['failed']  = (int)$row['failed'];
            if (!empty($row['last_run'])) {
                $data['smsStats']['last_run'] = date('d M Y, g:i A', strtotime($row['last_run']));
            }
        }
    } catch (Throwable $e) {}

    // ── Recent Leads — ordered by actual creation time, newest first ──────────────
    $data['recentLeads'] = $db->query("
        SELECT * FROM leads
        WHERE archived IS NULL OR archived = 0
        ORDER BY created_at DESC, id DESC
        LIMIT 8
    ")->fetchAll();

    // ── Email automation history (last 10 sent) ───────────────────────────────────
    $data['emailHistory'] = [];
    try {
        $data['emailHistory'] = $db->query("
            SELECT q.id, q.recipient_name, q.recipient_email, q.subject,
                   q.triggered_status, q.rule_name, q.template_title_snapshot,
                   q.sent_at, q.body_html
            FROM   email_queue q
            WHERE  q.status = 'sent'
            ORDER  BY q.sent_at DESC
            LIMIT  10
        ")->fetchAll();
    } catch (Throwable $e) {}

    // ── SMS automation history (last 10 sent) ─────────────────────────────────────
    $data['smsHistory'] = [];
    try {
        $data['smsHistory'] = $db->query("
            SELECT q.id, q.recipient_name, q.phone_number, q.rendered_message,
                   q.triggered_status, q.rule_name, q.template_name_snapshot,
                   q.sent_at
            FROM   sms_queue q
            WHERE  q.status = 'sent'
            ORDER  BY q.sent_at DESC
            LIMIT  10
        ")->fetchAll();
    } catch (Throwable $e) {}

    return $data;
}

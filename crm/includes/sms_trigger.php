<?php
/**
 * Shared SMS-automation trigger helpers.
 * Mirrors includes/email_trigger.php — same function signatures, same dedup
 * model — so callers can fire email + SMS through a single, parallel API.
 *
 * Include in appointment_view.php, appointments.php, api.php (WP webhook),
 * and sms_process.php. Function-existence guard makes multi-include safe.
 */

require_once __DIR__ . '/../modules/sms/SmsConditionService.php';
require_once __DIR__ . '/../modules/sms/helpers.php';

if (!function_exists('triggerSmsOnStatusChange')) :

// ── One-time migration of legacy event rules → conditions ──────────────────────
//
// Pre-unification, sms_settings.php exposed an "event-key → template" rule table
// (sms_trigger_rules). Going forward, only sms_conditions drives triggering.
// On first load after the upgrade we lift each enabled event rule into an
// equivalent condition (direction='immediate', attendance_status mapped from
// event_key) so existing setups keep firing without admin intervention.
//
// Idempotent: skips when a matching condition already exists.

function _migrateSmsTriggerRulesToConditions(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        // Only run if the legacy table exists
        $hasLegacy = $db->query("SHOW TABLES LIKE 'sms_trigger_rules'")->fetchColumn();
        if (!$hasLegacy) return;

        $eventToStatus = [
            'appointment.confirmed' => 'confirmed',
            'appointment.paid'      => 'paid',
            'appointment.attended'  => 'attended',
            'appointment.cancelled' => 'cancelled',
            'appointment.no-show'   => 'no-show',
            'appointment.pending'   => 'pending',
        ];

        $rules = $db->query("
            SELECT event_key, template_id, is_enabled
            FROM   sms_trigger_rules
            WHERE  is_enabled = 1 AND template_id IS NOT NULL
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rules as $rule) {
            $status = $eventToStatus[$rule['event_key']] ?? null;
            if (!$status) continue;

            // Skip if an equivalent immediate condition already exists
            $exists = $db->prepare("
                SELECT 1 FROM sms_conditions
                WHERE  template_id = ?
                  AND  attendance_status = ?
                  AND  direction = 'immediate'
                LIMIT  1
            ");
            $exists->execute([(int)$rule['template_id'], $status]);
            if ($exists->fetchColumn()) continue;

            try {
                $db->prepare("
                    INSERT INTO sms_conditions
                        (template_id, attendance_status, course_type, days_after,
                         send_time, direction, send_once_per_lead, is_active, specific_date)
                    VALUES (?, ?, NULL, 0, '00:00:00', 'immediate', 0, 1, NULL)
                ")->execute([(int)$rule['template_id'], $status]);
            } catch (Throwable $e) {
                error_log('sms_trigger migration insert: ' . $e->getMessage());
            }
        }

        // Mark all legacy rows disabled so they cannot double-fire alongside conditions.
        try {
            $db->exec("UPDATE sms_trigger_rules SET is_enabled = 0");
        } catch (Throwable $e) {}
    } catch (Throwable $e) {
        error_log('_migrateSmsTriggerRulesToConditions: ' . $e->getMessage());
    }
}

// ── Rule name (delegates to SmsConditionService for a single source of truth) ──

function smsRuleName(string $templateName, array $cond): string
{
    return SmsConditionService::ruleName($templateName, $cond);
}

// ── Dry-run check ──────────────────────────────────────────────────────────────

/**
 * Returns matching rules and existing pending SMS for this appointment + status
 * change WITHOUT queuing anything. Used by the UI to prompt the admin.
 *
 * @return array{
 *   matching_rules: list<array{template_id:int,condition_id:int,template_name:string,rule_name:string}>,
 *   existing_pending: list<array{id:int,rule_name:string,template_name:string,triggered_status:string,scheduled_at:string}>
 * }
 */
function checkSmsForStatusChange(PDO $db, int $apptId, string $newStatus): array
{
    _migrateSmsTriggerRulesToConditions($db);
    $svc = new SmsConditionService($db);
    return $svc->checkForStatusChange($apptId, $newStatus);
}

function checkSmsForLeadStatusChange(PDO $db, int $leadId, string $newStatus): array
{
    _migrateSmsTriggerRulesToConditions($db);
    $svc = new SmsConditionService($db);
    return $svc->checkForLeadStatusChange($leadId, $newStatus);
}

// ── Cancel pending SMS by queue IDs ────────────────────────────────────────────

function cancelPendingSms(PDO $db, array $queueIds): int
{
    if (empty($queueIds)) return 0;
    $svc = new SmsConditionService($db);
    return $svc->cancelPending($queueIds);
}

// ── Main trigger ──────────────────────────────────────────────────────────────

/**
 * Fire SMS automation rules for a status change on an appointment.
 *
 * Same signature as triggerEmailsOnStatusChange() so call sites can fire both
 * channels with parallel one-liners.
 *
 * @return array{queued:int, skipped_dupes:list<array{template_id:int,condition_id:int,template_name:string,rule_name:string}>}
 */
function triggerSmsOnStatusChange(PDO $db, int $apptId, string $newStatus, bool $forceResend = false): array
{
    _migrateSmsTriggerRulesToConditions($db);
    $svc = new SmsConditionService($db);
    return $svc->triggerOnStatusChange($apptId, $newStatus, $forceResend);
}

// ── Lead status-change trigger (forms category only) ──────────────────────────

/**
 * Fire SMS automation rules when a form lead's status changes.
 * Mirrors triggerEmailsOnLeadStatusChange() for SMS — no appointment needed.
 *
 * @return array{queued:int, skipped_dupes:list<array{template_id:int,condition_id:int,template_name:string,rule_name:string}>}
 */
function triggerSmsOnLeadStatusChange(PDO $db, int $leadId, string $newStatus, bool $forceResend = false): array
{
    _migrateSmsTriggerRulesToConditions($db);
    $svc = new SmsConditionService($db);
    return $svc->triggerOnLeadStatusChange($leadId, $newStatus, $forceResend);
}

endif;

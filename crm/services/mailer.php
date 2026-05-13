<?php
// ── Mailer service — thin wrapper over includes/mailer.php ────────────────────
// Provides sendEmail() with a simpler call-site signature and maintains
// SMTP keepalive by threading the $reuse reference through the call chain.

if (!function_exists('sendMailAuto')) {
    require_once __DIR__ . '/../includes/mailer.php';
}

/**
 * Return (and cache) the email config array from config/email.php.
 */
function getEmailConfig(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config/email.php';
    }
    return $cfg;
}

/**
 * Send one transactional email.
 *
 * @param string $to          Recipient address
 * @param string $subject     Email subject line
 * @param string $html        Rendered HTML body (variables already substituted)
 * @param array  $attachments Filenames inside uploads/email_attachments/
 * @param array  $opts        Optional overrides: from_name, from_email, reply_to, to_name
 * @param mixed  &$reuse      PHPMailer instance passed by reference for SMTP keepalive
 * @return array{success:bool, error:string}
 */
function sendEmail(
    string $to,
    string $subject,
    string $html,
    array  $attachments = [],
    array  $opts        = [],
    &$reuse             = null
): array {
    $cfg       = getEmailConfig();
    $fromName  = $opts['from_name']  ?? $cfg['sender_name']  ?? 'Sender';
    $fromEmail = $opts['from_email'] ?? $cfg['sender_email'] ?? '';
    $replyTo   = $opts['reply_to']   ?? $fromEmail;
    $toName    = $opts['to_name']    ?? '';
    $ccEmails  = $opts['cc_emails']  ?? [];
    $bccEmails = $opts['bcc_emails'] ?? [];

    $ccEmails  = is_string($ccEmails)
        ? array_map('trim', explode(',', $ccEmails))
        : array_map('trim', $ccEmails);
    $bccEmails = is_string($bccEmails)
        ? array_map('trim', explode(',', $bccEmails))
        : array_map('trim', $bccEmails);

    $ccEmails  = array_values(array_filter($ccEmails,  fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    $bccEmails = array_values(array_filter($bccEmails, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));

    $result = sendMailAuto(
        $to, $toName, $subject, $html,
        $fromName, $fromEmail, $replyTo,
        $attachments, $reuse, $ccEmails, $bccEmails
    );
    // sendMailAuto updates $reuse by reference (SMTP keepalive); propagate it back.
    return ['success' => (bool)$result['success'], 'error' => $result['error'] ?? ''];
}

<?php
/**
 * Brevo SMTP mailer wrapper using PHPMailer.
 *
 * Brevo gotchas:
 *  - The From address MUST be verified in Brevo → Senders, Domains & Dedicated IPs.
 *    Unverified senders receive a "sender not valid" rejection.
 *  - Free tier: ~300 emails/day, ~100/hour. The processor's LIMIT 100 is compatible.
 *  - BREVO_SMTP_PASS is the SMTP key from Settings → SMTP & API → SMTP tab.
 *    It is NOT the Brevo API key — they are different credentials.
 *  - Port 587 uses STARTTLS (SMTPSecure = 'tls').
 *    Port 465 also works but requires SMTPSecure = 'ssl'.
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception as MailerException;

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';

/**
 * Send one email via Brevo SMTP.
 *
 * @param  string        $toEmail
 * @param  string        $toName
 * @param  string        $subject
 * @param  string        $bodyHtml
 * @param  string        $fromName
 * @param  string        $fromEmail
 * @param  string        $replyTo
 * @param  array         $attachments  Filenames in uploads/email_attachments/
 * @param  PHPMailer|null $reuse        Pass an already-opened instance to reuse the SMTP connection
 * @return array{success:bool, error:string, mailer:PHPMailer|null}
 */
function sendMail(
    string    $toEmail,
    string    $toName,
    string    $subject,
    string    $bodyHtml,
    string    $fromName,
    string    $fromEmail,
    string    $replyTo,
    array     $attachments = [],
    array     $ccEmails    = [],
    array     $bccEmails   = [],
    ?PHPMailer $reuse = null
): array {
    try {
        $mail = $reuse ?? new PHPMailer(true);

        if ($reuse === null) {
            $mail->isSMTP();
            $mail->Host       = BREVO_SMTP_HOST;
            $mail->Port       = BREVO_SMTP_PORT;
            $mail->SMTPAuth   = true;
            $mail->Username   = BREVO_SMTP_USER;
            $mail->Password   = BREVO_SMTP_PASS;
            $mail->SMTPSecure = BREVO_SMTP_SECURE === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPKeepAlive = true;
        }

        $mail->clearAddresses();
        $mail->clearAttachments();
        $mail->clearReplyTos();
        $mail->clearCCs();
        $mail->clearBCCs();

        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($toEmail, $toName);
        $mail->addReplyTo($replyTo ?: $fromEmail);
        foreach ($ccEmails as $cc) {
            if (filter_var($cc, FILTER_VALIDATE_EMAIL)) {
                $mail->addCC($cc);
            }
        }
        foreach ($bccEmails as $bcc) {
            if (filter_var($bcc, FILTER_VALIDATE_EMAIL)) {
                $mail->addBCC($bcc);
            }
        }

        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        $mail->Body    = $bodyHtml;

        $attachDir = __DIR__ . '/../uploads/email_attachments/';
        foreach ($attachments as $filename) {
            $filepath = $attachDir . basename($filename);
            if (file_exists($filepath)) {
                $mail->addAttachment($filepath, basename($filename));
            }
            // Missing attachments are silently skipped to match existing behaviour
        }

        $mail->send();
        return ['success' => true, 'error' => '', 'mailer' => $mail];

    } catch (MailerException $e) {
        $errMsg = isset($mail) ? ($mail->ErrorInfo ?: $e->getMessage()) : $e->getMessage();
        return ['success' => false, 'error' => $errMsg, 'mailer' => $reuse];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage(), 'mailer' => $reuse];
    }
}

/**
 * Wrapper that routes through Brevo SMTP when USE_BREVO_SMTP is true,
 * or falls back to PHP mail() when false.
 * Flip USE_BREVO_SMTP in config.php to roll back instantly.
 */
function sendMailAuto(
    string    $toEmail,
    string    $toName,
    string    $subject,
    string    $bodyHtml,
    string    $fromName,
    string    $fromEmail,
    string    $replyTo,
    array     $attachments = [],
    ?PHPMailer &$reuse = null,
    array     $ccEmails  = [],
    array     $bccEmails = []
): array {
    if (USE_BREVO_SMTP) {
        $result = sendMail($toEmail, $toName, $subject, $bodyHtml, $fromName, $fromEmail, $replyTo, $attachments, $ccEmails, $bccEmails, $reuse);
        $reuse  = $result['mailer'] ?? $reuse;
        return $result;
    }

    // ── Fallback: original PHP mail() path ────────────────────────────────────
    $toAddress = $toName ? ($toName . ' <' . $toEmail . '>') : $toEmail;
    $success   = false;
    $errMsg    = '';

    $validCc  = array_filter($ccEmails,  fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
    $validBcc = array_filter($bccEmails, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));

    try {
        if (!empty($attachments)) {
            $boundary    = 'b_' . md5(uniqid('', true));
            $headersArray = [
                'MIME-Version: 1.0',
                'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
                'From: '     . $fromName . ' <' . $fromEmail . '>',
                'Reply-To: ' . ($replyTo ?: $fromEmail),
                'X-Mailer: PHP/' . PHP_VERSION,
            ];
            if ($validCc)  { $headersArray[] = 'Cc: '  . implode(', ', $validCc); }
            if ($validBcc) { $headersArray[] = 'Bcc: ' . implode(', ', $validBcc); }
            $headers = implode("\r\n", $headersArray);
            $body = '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\n"
                  . "Content-Transfer-Encoding: base64\r\n\r\n"
                  . chunk_split(base64_encode($bodyHtml)) . "\r\n";
            $attachDir = __DIR__ . '/../uploads/email_attachments/';
            foreach ($attachments as $filename) {
                $fp = $attachDir . basename($filename);
                if (!file_exists($fp)) continue;
                $body .= '--' . $boundary . "\r\nContent-Type: application/octet-stream; name=\""
                       . basename($filename) . "\"\r\nContent-Disposition: attachment; filename=\""
                       . basename($filename) . "\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                       . chunk_split(base64_encode(file_get_contents($fp))) . "\r\n";
            }
            $body   .= '--' . $boundary . '--';
            $success = mail($toAddress, $subject, $body, $headers);
        } else {
            $headersArray = [
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'From: '     . $fromName . ' <' . $fromEmail . '>',
                'Reply-To: ' . ($replyTo ?: $fromEmail),
                'X-Mailer: PHP/' . PHP_VERSION,
            ];
            if ($validCc)  { $headersArray[] = 'Cc: '  . implode(', ', $validCc); }
            if ($validBcc) { $headersArray[] = 'Bcc: ' . implode(', ', $validBcc); }
            $headers = implode("\r\n", $headersArray);
            $success = mail($toAddress, $subject, $bodyHtml, $headers);
        }
    } catch (\Throwable $e) {
        $errMsg = $e->getMessage();
    }

    if (!$success && $errMsg === '') {
        $errMsg = 'mail() returned false — check server mail configuration';
    }

    return ['success' => $success, 'error' => $errMsg, 'mailer' => null];
}

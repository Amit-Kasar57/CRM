<?php
/**
 * Shared helper functions for the SMS module.
 * Pure utility functions — no class, no DB dependency.
 */

if (!function_exists('woo_attr_key_to_var_tag')) :
function woo_attr_key_to_var_tag(string $key): string
{
    $key = preg_replace('/^pa_/', '', $key);
    $key = str_replace(['-', '_', ' '], ' ', $key);
    return '{{Attr_' . str_replace(' ', '', ucwords(strtolower($key))) . '}}';
}
endif;

if (!function_exists('smsReplaceVars')) :

function smsReplaceVars(string $body, array $row, array $extraVars = []): string
{
    $fullName           = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
    $preferredFirstName = explode(' ', trim($row['preferred_name'] ?? '') ?: trim($row['first_name'] ?? ''))[0] ?? '';
    $courseDate         = '';
    if (!empty($row['appointment_date'])) {
        $ts = strtotime($row['appointment_date']);
        $courseDate = $ts ? date('d F, Y', $ts) : $row['appointment_date'];
    }
    $courseTime = '';
    if (!empty($row['appointment_time'])) {
        $ts = strtotime('1970-01-01 ' . $row['appointment_time']);
        $courseTime = $ts !== false ? date('g:i A', $ts) : $row['appointment_time'];
    }
    $statusLabel    = ucfirst(str_replace('-', ' ', trim($row['status'] ?? '')));
    $courseLocation = trim($row['training_location'] ?? '');
    $courseAddress  = trim($row['training_address'] ?? '');
    $vars = [
        '{{Name}}'               => $fullName,
        '{{PreferredFirstName}}' => $preferredFirstName,
        '{{Email}}'              => trim($row['email'] ?? ''),
        '{{Phone}}'              => trim($row['phone'] ?? ''),
        '{{CourseName}}'         => trim($row['woo_product_name'] ?? '') ?: trim($row['course_name'] ?? ''),
        '{{CourseType}}'         => trim($row['course_type'] ?? $row['appt_course_type'] ?? ''),
        '{{CourseDate}}'         => $courseDate,
        '{{CourseTime}}'         => $courseTime,
        '{{CourseLocation}}'     => $courseLocation,
        '{{CourseAddress}}'      => $courseAddress,
        '{{AttendanceStatus}}'   => $statusLabel,
        '{{AmountPaid}}'         => '£' . number_format((float)($row['amount_paid'] ?? 0), 2),
        '{{PaymentMethod}}'      => trim($row['payment_method'] ?? ''),
        '{{Qualification}}'      => trim($row['qualification'] ?? ''),
        // Backward-compat aliases
        '{{PreferredName}}'      => $preferredFirstName,
        '{{Location}}'           => $courseLocation,
        '{{TrainingAddress}}'    => $courseAddress,
        '{{AppointmentDate}}'    => $courseDate,
        '{{Status}}'             => $statusLabel,
    ];
    // Merge dynamic product-attribute variables (e.g. {{Attr_TrainingVenue}})
    if (!empty($extraVars)) {
        $vars = array_merge($vars, $extraVars);
    }
    return str_replace(array_keys($vars), array_values($vars), $body);
}

/**
 * Normalise a phone number to E.164 format using the given default country code.
 *
 * Rules applied in order:
 *  1. Already E.164 (+XX…)  → return as-is
 *  2. International 00-prefix (00XX…) → convert to +XX…
 *  3. Starts with 0  → strip the 0 and prepend $defaultCode
 *  4. Plain digits   → prepend $defaultCode directly
 *
 * @param string $defaultCode  E.164 country code including +, e.g. "+44"
 */
function formatPhoneE164(string $phone, string $defaultCode = '+44'): string
{
    $phone = preg_replace('/[^\d+]/', '', $phone);
    if (empty($phone)) return '';

    // Already has country code
    if (substr($phone, 0, 1) === '+') {
        return $phone;
    }
    // International 00-prefix
    if (substr($phone, 0, 2) === '00') {
        return '+' . substr($phone, 2);
    }
    // Leading 0 — replace with country code
    if (substr($phone, 0, 1) === '0') {
        return $defaultCode . substr($phone, 1);
    }
    // Plain number — prepend country code
    return $defaultCode . $phone;
}

function smsCharCount(string $text): array
{
    $len = mb_strlen($text, 'UTF-8');
    if ($len <= 160) {
        return ['chars' => $len, 'parts' => 1, 'remaining' => 160 - $len];
    }
    $parts = (int)ceil($len / 153);
    return ['chars' => $len, 'parts' => $parts, 'remaining' => ($parts * 153) - $len];
}

endif;

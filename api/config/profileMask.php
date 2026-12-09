<?php
/*
 * Profile masking: key personal data (mobile, personal email, bank account,
 * PAN, Aadhaar, UAN, ESI, family Aadhaar) is sent masked until the employee
 * verifies an OTP emailed to their official address (COM_EMAIL).
 * The unlock lasts PROFILE_REVEAL_MINUTES and is kept in the PHP session.
 * OTP endpoint: common/profile/profileRevealOtp.php
 */

const PROFILE_REVEAL_MINUTES = 10;
const PROFILE_OTP_VALID_MINUTES = 10;
const PROFILE_OTP_RESEND_SECONDS = 60;
const PROFILE_OTP_MAX_ATTEMPTS = 5;

/* Employee fields that are masked; 'email' fields keep the domain. */
const PROFILE_MASKED_FIELDS = [
    'CELL'      => 'number',
    'PER_EMAIL' => 'email',
    'BANK_ACCT' => 'number',
    'IT_NO'     => 'number',
    'AADHAR_NO' => 'number',
    'UAN_NO'    => 'number',
    'ESIC_NO'   => 'number',
];

function profileRevealUntil(): int
{
    $until = (int)($_SESSION['profile_reveal_until'] ?? 0);
    $owner = (string)($_SESSION['profile_reveal_emp'] ?? '');
    if ($until <= time() || $owner !== (string)($_SESSION['emp_code'] ?? '')) {
        return 0;
    }
    return $until;
}

function isProfileRevealed(): bool
{
    return profileRevealUntil() > 0;
}

/* XXXXXXXX1234: all but the last 4 characters replaced. */
function maskProfileNumber($value): string
{
    $value = trim((string)$value);
    $len = strlen($value);
    if ($len === 0) {
        return '';
    }
    if ($len <= 4) {
        return str_repeat('X', $len);
    }
    return str_repeat('X', $len - 4) . substr($value, -4);
}

function maskProfileEmail($value): string
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    [$user, $domain] = array_pad(explode('@', $value, 2), 2, '');
    $keep = strlen($user) <= 2 ? 1 : 2;
    return substr($user, 0, $keep) . str_repeat('*', max(3, strlen($user) - $keep)) . ($domain !== '' ? '@' . $domain : '');
}

function maskProfileValue($value, string $kind): string
{
    return $kind === 'email' ? maskProfileEmail($value) : maskProfileNumber($value);
}

/* Masks the key fields of an employee row (keys as in PROFILE_MASKED_FIELDS). */
function maskEmployeeRow(?array $row): ?array
{
    if (!$row) {
        return $row;
    }
    foreach (PROFILE_MASKED_FIELDS as $field => $kind) {
        if (array_key_exists($field, $row) && $row[$field] !== null && $row[$field] !== '') {
            $row[$field] = maskProfileValue($row[$field], $kind);
        }
    }
    return $row;
}

function maskFamilyRow(?array $row): ?array
{
    if ($row && !empty($row['AADHAAR'])) {
        $row['AADHAAR'] = maskProfileNumber($row['AADHAAR']);
    }
    return $row;
}

/*
 * True when a value sent back by a form is exactly the masked form of the
 * stored value, i.e. the employee did not change the field. The caller then
 * keeps the stored value.
 */
function isUnchangedMasked($submitted, $stored, string $kind = 'number'): bool
{
    $submitted = trim((string)$submitted);
    $stored = trim((string)$stored);
    if ($submitted === '' || $stored === '') {
        return false;
    }
    return $submitted !== $stored && $submitted === maskProfileValue($stored, $kind);
}

/* True when a value looks masked (XXXX1234 or ab***@x.com) but matches nothing stored. */
function looksMasked($value, string $kind = 'number'): bool
{
    // emails can legitimately contain "XX", so only the *** form counts for them
    $pattern = $kind === 'email' ? '/\*{3,}/' : '/X{2,}|\*{3,}/';
    return (bool)preg_match($pattern, (string)$value);
}

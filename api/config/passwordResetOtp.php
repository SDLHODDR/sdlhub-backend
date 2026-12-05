<?php
/*
 * Forgot password: shared helpers for forgot_password.php, verify_otp.php and
 * reset_password.php.
 *
 * The OTP and its expiry are kept in SDL_USERS (RESET_OTP, OTP_EXPIRES_AT) on
 * $login_conn. The OTP is emailed to the official email (EPT_HR_EMPLOYEE_INFO.COM_EMAIL)
 * through the ePortal mail queue (EPT_BCS_MAILBOX_EPP), like the other ePortal mails.
 *
 * Every statement uses bind variables; all times are database times (SYSDATE).
 */

const RESET_OTP_VALID_MINUTES = 10;   // an emailed OTP can take a minute or two to arrive
const RESET_OTP_RESEND_SECONDS = 60;  // same as the "Resend OTP in 60s" timer on the page

/* Parse + bind + execute. Returns the statement, or false (error logged). */
function otpExec($conn, string $sql, array $binds = [], int $mode = OCI_DEFAULT)
{
    $stmt = oci_parse($conn, $sql);
    if (!$stmt) {
        logOracleError(oci_error($conn), $sql);
        return false;
    }
    foreach ($binds as $name => &$value) {
        oci_bind_by_name($stmt, $name, $value, 4000);
    }
    unset($value);
    if (!oci_execute($stmt, $mode)) {
        logOracleError(oci_error($stmt), $sql);
        oci_free_statement($stmt);
        return false;
    }
    return $stmt;
}

/* One row (raw values, not HTML-encoded), [] when there is none, null on a database error. */
function otpRow($conn, string $sql, array $binds = []): ?array
{
    $stmt = otpExec($conn, $sql, $binds);
    if (!$stmt) {
        return null;
    }
    $row = oci_fetch_array($stmt, OCI_ASSOC + OCI_RETURN_NULLS);
    oci_free_statement($stmt);
    return is_array($row) ? $row : [];
}

/* True when this active user has this OTP and it has not expired. */
function isResetOtpValid($loginConn, string $empCode, string $otp): bool
{
    if (!preg_match('/^\d{6}$/', $otp)) {
        return false;
    }
    $row = otpRow($loginConn, "
        SELECT 1 OK
        FROM SDL_USERS
        WHERE EMP_CODE = :emp_code
          AND STATUS = 'A'
          AND RESET_OTP = :otp
          AND OTP_EXPIRES_AT >= SYSDATE
    ", [":emp_code" => $empCode, ":otp" => $otp]);

    if ($row === null) {
        apiResponse(false, "Password reset is not available right now. Please contact IT.", null, 500);
    }
    return !empty($row);
}

/* "sa****@gmail.com" */
function maskEmail(string $email): string
{
    [$user, $domain] = array_pad(explode("@", $email, 2), 2, "");
    $keep = strlen($user) <= 2 ? 1 : 2;
    return substr($user, 0, $keep) . str_repeat("*", max(3, strlen($user) - $keep)) . "@" . $domain;
}

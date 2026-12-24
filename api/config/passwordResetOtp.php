<?php
/*
 * Forgot password: shared helpers for forgot_password.php, verify_otp.php and
 * reset_password.php; the password save is also used by change_password.php.
 *
 * The OTP and its expiry are kept in SDL_USERS (RESET_OTP, OTP_EXPIRES_AT) on
 * db_login(). The OTP is emailed to the official email (EPT_HR_EMPLOYEE_INFO.COM_EMAIL)
 * through the ePortal mail queue (EPT_BCS_MAILBOX_EPP), like the other ePortal mails.
 *
 * A few employees also have a second login (e.g. a guest login) under their code: only
 * the login that matches the employee code is used here (LOGIN_CODE = EMP_CODE).
 *
 * Every statement uses bind variables; all times are database times (SYSDATE).
 */

const RESET_OTP_VALID_MINUTES = 10;   // an emailed OTP can take a minute or two to arrive
const RESET_OTP_RESEND_SECONDS = 60;  // same as the "Resend OTP in 60s" timer on the page
const RESET_PASS_COLUMN_SIZE = 100;   // PASS_WD in SDL_USERS and BCS_USERS (18 characters, encoded)
const RESET_HISTORY_COLUMN_SIZE = 50; // BCS_USER_DETAILS.USER_PASS (9 characters, encoded)
const RESET_HISTORY_KEEP = 5;         // old passwords kept per user, as in the old ePortal
const RESET_DEFAULT_FREQ_DAYS = 90;   // BCS_USERS.VALID_UPTO when the user has no PASSWD_FREQ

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
          AND LOGIN_CODE = EMP_CODE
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

/*
 * Saves the new password in SDL_USERS and in BCS_USERS, as the old ePortal did
 * (login.php, changePassword). The caller commits, or rolls back on false.
 * Forgot password: saveResetPassword(); change password while logged in: saveUserPassword().
 *
 * Both are saved on the EPP connection, in one transaction. On live, the trigger
 * BI_SYNC_BCS_USERS copies every BCS_USERS update to SDL_USERS:
 *   - a password saved only in SDL_USERS is overwritten by the old one later on;
 *   - with two connections, the trigger would wait for our own lock on SDL_USERS.
 */
function saveResetPassword($eppConn, string $empCode, string $otp, string $encoded): bool
{
    return saveUserPassword($eppConn, $empCode, $encoded, $otp);
}

/*
 * The save itself, for forgot password (with the OTP, checked and used up here) and for
 * change password while logged in (change_password.php: no OTP, the current password was
 * checked instead; any OTP still pending is cleared too).
 */
function saveUserPassword($eppConn, string $empCode, string $encoded, ?string $otp = null): bool
{
    $binds = [":pass_wd" => $encoded, ":emp_code" => $empCode];
    if ($otp !== null) {
        $binds[":otp"] = $otp;
    }
    $stmt = otpExec($eppConn, "
        UPDATE SDLUSERS.SDL_USERS
        SET PASS_WD = :pass_wd,
            RESET_OTP = NULL,
            OTP_EXPIRES_AT = NULL,
            LAST_PWD_CHGDATE = SYSDATE
        WHERE EMP_CODE = :emp_code
          AND LOGIN_CODE = EMP_CODE
          AND STATUS = 'A'" . ($otp !== null ? "
          AND RESET_OTP = :otp" : "") . "
    ", $binds);
    if (!$stmt || oci_num_rows($stmt) !== 1) {
        return false;
    }

    $stmt = otpExec($eppConn, "
        UPDATE BCS_USERS
        SET PASS_WD = :pass_wd,
            LAST_PWD_CHGDATE = SYSDATE,
            BLOCK_TILL = NULL,
            VALID_UPTO = SYSDATE + NVL(PASSWD_FREQ, " . RESET_DEFAULT_FREQ_DAYS . ")
        WHERE CODE = :emp_code
          AND STATUS = 'A'
    ", [":pass_wd" => $encoded, ":emp_code" => $empCode]);
    if (!$stmt) {
        return false;
    }
    if (oci_num_rows($stmt) === 0) {
        return true;   // no active EPP login: only the SDL Hub password changes
    }

    return saveResetPasswordHistory($eppConn, $empCode, $encoded);
}

/* Password history (BCS_USER_DETAILS): at the limit, the oldest one makes room for the new one. */
function saveResetPasswordHistory($eppConn, string $empCode, string $encoded): bool
{
    if (strlen($encoded) > RESET_HISTORY_COLUMN_SIZE) {
        return true;   // does not fit in USER_PASS; it must not stop the reset
    }

    $deleted = otpExec($eppConn, "
        DELETE FROM BCS_USER_DETAILS
        WHERE ID = (SELECT MIN(ID) FROM BCS_USER_DETAILS WHERE USER_ID = :emp_code
                    HAVING COUNT(*) >= " . RESET_HISTORY_KEEP . ")
    ", [":emp_code" => $empCode]);

    // ID is filled by the trigger BI_BCS_USER_DETAILS.
    return $deleted && otpExec($eppConn, "
        INSERT INTO BCS_USER_DETAILS (USER_ID, USER_PASS) VALUES (:emp_code, :pass_wd)
    ", [":emp_code" => $empCode, ":pass_wd" => $encoded]);
}

<?php

require_once __DIR__ . "/cors.php";
require_once __DIR__ . "/config/db.php";

$login_conn = db_login();
$sql___func___con = $login_conn;   // SDL_USERS database

require_once __DIR__ . "/config/functions.php";
require_once __DIR__ . "/config/utils.php";
require_once __DIR__ . "/config/emp_func.php";
require_once __DIR__ . "/config/passwordResetOtp.php";

header("Content-Type: application/json");

/*
 * Forgot password, step 1: email a 6-digit OTP to the employee.
 * The address is the official email on the employee's profile (Email (Off), COM_EMAIL).
 * The OTP itself is never returned to the browser.
 */

if (!$login_conn) {
    apiResponse(false, "Database connection failed.", null, 500);
}

try {

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        apiResponse(false, "Invalid request.", null, 400);
    }

    $empCode = trim((string)($data['emp_code'] ?? ''));
    if ($empCode === '') {
        apiResponse(false, "Employee code required.", null, 400);
    }

    /* ---------- active user (and was an OTP sent in the last minute?) ---------- */
    $user = otpRow($login_conn, "
        SELECT EMP_CODE,
               CASE WHEN OTP_EXPIRES_AT > SYSDATE + (:valid_min * 60 - :resend_sec) / 86400
                    THEN 'Y' ELSE 'N' END RECENT
        FROM SDL_USERS
        WHERE EMP_CODE = :emp_code
          AND LOGIN_CODE = EMP_CODE
          AND STATUS = 'A'
    ", [
        ":emp_code"   => $empCode,
        ":valid_min"  => (string)RESET_OTP_VALID_MINUTES,
        ":resend_sec" => (string)RESET_OTP_RESEND_SECONDS,
    ]);

    if ($user === null) {   // database error (logged), e.g. the OTP columns are missing
        apiResponse(false, "Password reset is not available right now. Please contact IT.", null, 500);
    }
    if (empty($user)) {
        apiResponse(false, "Employee not found.", null, 404);
    }

    if (($user['RECENT'] ?? 'N') === 'Y') {
        apiResponse(false, "An OTP was sent less than a minute ago. Please check your email or try again shortly.");
    }

    /* ---------- email from the profile ---------- */
    $eportalConn = db_eportal();
    if (!$eportalConn) {
        apiResponse(false, "Database connection failed.", null, 500);
    }

    $emp = otpRow($eportalConn, "
        SELECT TRIM(HEI.COM_EMAIL) COM_EMAIL,
               TRIM(E.EMP_FNAME)   EMP_FNAME
        FROM EPT_HR_EMPLOYEE_INFO HEI
        LEFT JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = HEI.EMP_CODE
        WHERE HEI.EMP_CODE = :emp_code
    ", [":emp_code" => $empCode]) ?? [];

    $email = strtolower($emp['COM_EMAIL'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiResponse(false, "No official email address is registered on your profile. Please contact HR to reset your password.");
    }

    // MAIL_SKIP_EMAILS is not checked: it keeps notification mails (outdoor duty, ticket booking)
    // from an address, not the OTP the employee asks for to reset their own password.

    /* ---------- save the OTP ---------- */
    $otp = (string)random_int(100000, 999999);

    $saved = otpExec($login_conn, "
        UPDATE SDL_USERS
        SET RESET_OTP = :otp,
            OTP_EXPIRES_AT = SYSDATE + :valid_min / 1440
        WHERE EMP_CODE = :emp_code
          AND LOGIN_CODE = EMP_CODE
          AND STATUS = 'A'
    ", [
        ":otp"       => $otp,
        ":valid_min" => (string)RESET_OTP_VALID_MINUTES,
        ":emp_code"  => $empCode,
    ]);

    if (!$saved) {
        oci_rollback($login_conn);
        apiResponse(false, "Unable to process your request.", null, 500);
    }

    /* ---------- queue the email (ePortal mail queue) ---------- */
    $name = ucwords(strtolower($emp['EMP_FNAME'] ?? '')) ?: 'Employee';
    $minutes = RESET_OTP_VALID_MINUTES;
    $subject = "SDL Hub password reset OTP";
    $body = "Dear " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ",<br><br>"
        . "We received a request to reset your SDL Hub password.<br><br>"
        . "Your OTP is: <b style=\"font-size:18px;letter-spacing:3px;\">{$otp}</b><br><br>"
        . "This OTP is valid for {$minutes} minutes. Do not share it with anyone.<br>"
        . "If you did not ask to reset your password, ignore this email; your password will not change.<br><br>"
        . "Regards,<br>SDL Hub";

    $mailId = null;
    $mail = oci_parse($eportalConn, "
        INSERT INTO EPT_BCS_MAILBOX_EPP (ID, SUBJECT, MAIL_BODY, ATTACHMENT, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
        VALUES (NULL, :subject, :body, NULL, 'N', SYSDATE, :emp_code, 'Forgot Password OTP')
        RETURNING ID INTO :mid
    ");
    oci_bind_by_name($mail, ":subject", $subject);
    oci_bind_by_name($mail, ":body", $body);
    oci_bind_by_name($mail, ":emp_code", $empCode);
    oci_bind_by_name($mail, ":mid", $mailId, 40);

    $queued = oci_execute($mail, OCI_DEFAULT);
    if (!$queued) {
        logOracleError(oci_error($mail), "forgot_password.php: EPT_BCS_MAILBOX_EPP");
    } else {
        $queued = (bool)otpExec($eportalConn, "
            INSERT INTO EPT_BCS_MAILBOX_EPP_DETAILS (ID, MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC)
            VALUES (NULL, :mail_id, :email_to, NULL, NULL)
        ", [":mail_id" => (string)$mailId, ":email_to" => $email]);
    }

    if (!$queued) {
        oci_rollback($eportalConn);
        oci_rollback($login_conn);   // no mail, so do not keep the OTP either
        apiResponse(false, "Unable to send the OTP email. Please try again later.", null, 500);
    }

    oci_commit($eportalConn);
    oci_commit($login_conn);

    $masked = maskEmail($email);
    apiResponse(true, "OTP sent to your official email {$masked}.", [
        "email"         => $masked,
        "valid_minutes" => RESET_OTP_VALID_MINUTES,
    ]);

} catch (Throwable $e) {

    logOracleError(["message" => $e->getMessage()], "forgot_password.php");
    apiResponse(false, "Unable to process your request.", null, 500);
}

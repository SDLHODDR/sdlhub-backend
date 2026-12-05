<?php

require_once __DIR__ . "/cors.php";
require_once __DIR__ . "/config/db.php";

$login_conn = db_login();
$sql___func___con = $login_conn;

require_once __DIR__ . "/config/functions.php";
require_once __DIR__ . "/config/utils.php";
require_once __DIR__ . "/config/passwordResetOtp.php";

header("Content-Type: application/json");

/*
 * Forgot password, step 3: set the new password.
 * Only with the emailed OTP (checked again here); the OTP is cleared afterwards
 * so it cannot be used twice.
 */

if (!$login_conn) {
    apiResponse(false, "Database connection failed.", null, 500);
}

try {

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        apiResponse(false, "Invalid request.", null, 400);
    }

    $empCode     = trim((string)($data['emp_code'] ?? ''));
    $otp         = trim((string)($data['otp'] ?? ''));
    $newPassword = trim((string)($data['password'] ?? ''));

    if ($empCode === '' || $otp === '' || $newPassword === '') {
        apiResponse(false, "Missing required fields.", null, 400);
    }

    if (strlen($newPassword) < 8) {
        apiResponse(false, "Password must be at least 8 characters.");
    }

    if (!isResetOtpValid($login_conn, $empCode, $otp)) {
        apiResponse(false, "Your OTP is invalid or has expired. Please request a new OTP.");
    }

    $updated = otpExec($login_conn, "
        UPDATE SDL_USERS
        SET PASS_WD = :pass_wd,
            RESET_OTP = NULL,
            OTP_EXPIRES_AT = NULL,
            LAST_PWD_CHGDATE = SYSDATE
        WHERE EMP_CODE = :emp_code
          AND STATUS = 'A'
          AND RESET_OTP = :otp
    ", [
        ":pass_wd"  => encodel($newPassword),
        ":emp_code" => $empCode,
        ":otp"      => $otp,
    ]);

    if (!$updated || oci_num_rows($updated) !== 1) {
        oci_rollback($login_conn);
        apiResponse(false, "Unable to update password.", null, 500);
    }

    oci_commit($login_conn);

    recordUserAuthLog($login_conn, $empCode, 'R');

    apiResponse(true, "Password updated successfully.");

} catch (Throwable $e) {

    logOracleError(["message" => $e->getMessage()], "reset_password.php");
    apiResponse(false, "Unable to update password.", null, 500);
}

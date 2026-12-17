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
 *
 * The password is saved in SDL_USERS (SDL Hub login) and in EPPLIVE.BCS_USERS (login
 * of the old EPP / HRMS / ePortal), see saveResetPassword().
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

    $encoded = encodel($newPassword);
    if (strlen($encoded) > RESET_PASS_COLUMN_SIZE) {
        apiResponse(false, "Password is too long. Please use 18 characters or fewer.");
    }

    $eppConn = db_epplive();
    if (!$eppConn) {
        apiResponse(false, "Password reset is not available right now. Please contact IT.", null, 500);
    }

    if (!saveResetPassword($eppConn, $empCode, $otp, $encoded)) {
        oci_rollback($eppConn);
        apiResponse(false, "Unable to update password.", null, 500);
    }

    if (!oci_commit($eppConn)) {
        logOracleError(oci_error($eppConn), "reset_password.php: commit");
        oci_rollback($eppConn);
        apiResponse(false, "Unable to update password.", null, 500);
    }

    recordUserAuthLog($login_conn, $empCode, 'R');

    apiResponse(true, "Password updated successfully.");

} catch (Throwable $e) {

    logOracleError(["message" => $e->getMessage()], "reset_password.php");
    apiResponse(false, "Unable to update password.", null, 500);
}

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
 * Forgot password, step 2: check the emailed OTP.
 * The OTP is kept (not cleared) so reset_password.php can check it again:
 * the password changes only with a valid, unexpired OTP.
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
    $otp     = trim((string)($data['otp'] ?? ''));

    if ($empCode === '' || $otp === '') {
        apiResponse(false, "Employee code and OTP are required.", null, 400);
    }

    if (!isResetOtpValid($login_conn, $empCode, $otp)) {
        apiResponse(false, "Invalid or expired OTP.");
    }

    apiResponse(true, "OTP verified successfully.");

} catch (Throwable $e) {

    logOracleError(["message" => $e->getMessage()], "verify_otp.php");
    apiResponse(false, "Unable to verify OTP.", null, 500);
}

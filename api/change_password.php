<?php

require_once __DIR__ . "/config/session.php";
require_once __DIR__ . "/cors.php";
require_once __DIR__ . "/config/db.php";
require_once __DIR__ . "/config/validateCsrf.php";   // X-CSRF-Token must match the session

$login_conn = db_login();
$sql___func___con = $login_conn;

require_once __DIR__ . "/config/functions.php";
require_once __DIR__ . "/config/utils.php";
require_once __DIR__ . "/config/passwordResetOtp.php";

header("Content-Type: application/json");

/*
 * Change password while logged in (profile menu > Change Password), in every portal.
 * The current password is asked instead of an emailed OTP. The new password is saved in the
 * same places as forgot password (SDL_USERS and EPPLIVE.BCS_USERS, with the history), see
 * saveUserPassword() in config/passwordResetOtp.php. The user stays logged in.
 *
 * Wrong current password: after CHANGE_PWD_MAX_TRIES in a row, the change is refused for
 * CHANGE_PWD_LOCK_MINUTES (kept in the session), so the password cannot be guessed from an
 * open session.
 */

const CHANGE_PWD_MAX_TRIES = 5;
const CHANGE_PWD_LOCK_MINUTES = 15;

/* Error for one field of the form (shown under it). */
function changePwdFail(string $message, string $field = "", int $code = 200): void
{
    apiResponse(false, $message, $field !== "" ? ["field" => $field] : null, $code);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$empCode = trim((string)($_SESSION['emp_code'] ?? ''));
if ($empCode === '') {
    apiResponse(false, "Unauthorized access.", null, 401);
}

if (!$login_conn) {
    apiResponse(false, "Database connection failed.", null, 500);
}

try {

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        apiResponse(false, "Invalid request.", null, 400);
    }

    // Trimmed, as at login (auth.php).
    $current     = trim((string)($data['current_password'] ?? ''));
    $newPassword = trim((string)($data['password'] ?? ''));

    $lockedUntil = (int)($_SESSION['change_pwd_locked_until'] ?? 0);
    if ($lockedUntil > time()) {
        $mins = (int)ceil(($lockedUntil - time()) / 60);
        changePwdFail("Too many wrong attempts. Please try again in {$mins} minute" . ($mins === 1 ? "" : "s") . ".", "current_password");
    }

    if ($current === '') {
        changePwdFail("Please enter your current password.", "current_password");
    }
    if ($newPassword === '') {
        changePwdFail("Please enter a new password.", "password");
    }
    if (strlen($newPassword) < 8) {
        changePwdFail("Password must be at least 8 characters.", "password");
    }
    if ($newPassword === $current) {
        changePwdFail("The new password must be different from the current one.", "password");
    }

    $encoded = encodel($newPassword);
    if (strlen($encoded) > RESET_PASS_COLUMN_SIZE) {
        changePwdFail("Password is too long. Please use 18 characters or fewer.", "password");
    }

    // The current password, checked as at login.
    $row = otpRow($login_conn, "
        SELECT 1 OK
          FROM SDL_USERS
         WHERE EMP_CODE = :emp_code
           AND LOGIN_CODE = EMP_CODE
           AND STATUS = 'A'
           AND PASS_WD = :pass_wd
    ", [":emp_code" => $empCode, ":pass_wd" => encodel($current)]);

    if ($row === null) {
        apiResponse(false, "Password change is not available right now. Please contact IT.", null, 500);
    }
    if (!$row) {
        $tries = (int)($_SESSION['change_pwd_tries'] ?? 0) + 1;
        if ($tries >= CHANGE_PWD_MAX_TRIES) {
            $_SESSION['change_pwd_locked_until'] = time() + CHANGE_PWD_LOCK_MINUTES * 60;
            $_SESSION['change_pwd_tries'] = 0;
            changePwdFail("Too many wrong attempts. Please try again in " . CHANGE_PWD_LOCK_MINUTES . " minutes.", "current_password");
        }
        $_SESSION['change_pwd_tries'] = $tries;
        $left = CHANGE_PWD_MAX_TRIES - $tries;
        changePwdFail("Current password is not correct. {$left} attempt" . ($left === 1 ? "" : "s") . " left.", "current_password");
    }
    unset($_SESSION['change_pwd_tries'], $_SESSION['change_pwd_locked_until']);
    session_write_close();   // nothing more to keep in the session

    $eppConn = db_epplive();
    if (!$eppConn) {
        apiResponse(false, "Password change is not available right now. Please contact IT.", null, 500);
    }

    if (!saveUserPassword($eppConn, $empCode, $encoded)) {
        oci_rollback($eppConn);
        apiResponse(false, "Unable to change the password. Nothing was changed.", null, 500);
    }

    if (!oci_commit($eppConn)) {
        logOracleError(oci_error($eppConn), "change_password.php: commit");
        oci_rollback($eppConn);
        apiResponse(false, "Unable to change the password. Nothing was changed.", null, 500);
    }

    recordUserAuthLog($login_conn, $empCode, 'R');   // shown as a password reset in the login report

    apiResponse(true, "Your password has been changed. Use the new password from your next login.");

} catch (Throwable $e) {

    logOracleError(["message" => $e->getMessage()], "change_password.php");
    apiResponse(false, "Unable to change the password.", null, 500);
}

<?php
/*
 * A new temporary password for a guest user (Maintenance > Guest Users).
 * Request:  POST { code }
 * Response: data.password, shown once for IT to give to the guest. Any lock-out from wrong
 * passwords is cleared. Disabled guests are enabled first (edit the guest).
 */

require_once __DIR__ . "/guestCommon.php";

try {
    $me = (string)$empCode;
    guestRequireAdmin($me);

    $code = strtoupper(trim((string)($data['code'] ?? '')));
    $guest = guestIsCode($code) ? plainRec(singRec("SELECT GUEST_CODE, STATUS FROM EPT_GUEST WHERE GUEST_CODE = :c", [':c' => $code]) ?: []) : [];
    if (!$guest) {
        apiResponse(false, "This guest no longer exists. Please reload the page.", null, 404);
    }
    if ($guest['STATUS'] !== 'A') {
        apiResponse(false, "This guest is disabled. Edit the guest and make them Active first.", null, 400);
    }

    $login = db_login();
    $password = guestTempPassword();
    $stmt = $login ? oci_parse($login,
        "UPDATE SDL_USERS SET PASS_WD = :pw, BLOCK_TILL = NULL, RESET_OTP = NULL, OTP_EXPIRES_AT = NULL,
                CHG_ON = SYSDATE, CHG_BY = :me
          WHERE LOGIN_CODE = :code AND EMP_CODE = :code AND STATUS = 'A'") : false;
    $encoded = encodel($password);
    if ($stmt) {
        oci_bind_by_name($stmt, ':pw', $encoded);
        oci_bind_by_name($stmt, ':me', $me);
        oci_bind_by_name($stmt, ':code', $code);
    }
    if (!$stmt || !oci_execute($stmt, OCI_NO_AUTO_COMMIT) || oci_num_rows($stmt) !== 1 || !oci_commit($login)) {
        if ($stmt) {
            logOracleError(oci_error($stmt) ?: ['message' => 'guest login not found or not active'], 'resetGuestPassword');
        }
        if ($login) {
            oci_rollback($login);
        }
        apiResponse(false, "Unable to reset the password. Please try again.", null, 500);
    }

    apiResponse(true, "New password for {$code} set.", ['code' => $code, 'password' => $password]);
} catch (Throwable $e) {
    error_log("guest resetGuestPassword: " . $e->getMessage());
    apiResponse(false, "Unable to reset the password.", null, 500);
}

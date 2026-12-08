<?php
/*
 * Takes a user off a profile (old user_rights_sv.php deleteUser).
 * Request: POST { code (PROFILE_ID), userCode }
 * Response: { profile (reloaded) }
 */

require_once __DIR__ . "/profileCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppProfAccess($empCode);
    $id = trim((string)($data['code'] ?? ''));
    $userCode = trim((string)($data['userCode'] ?? ''));
    if (!eppProfGet($id) || $userCode === '') {
        apiResponse(false, "Invalid request.", null, 400);
    }
    $b = [':p_id' => $id, ':p_user' => $userCode];
    $n = eppTaskExec("DELETE FROM BCS_USER_RIGHTS WHERE PROFILE_ID = :p_id AND TRIM(USER_CODE) = :p_user", $b);
    oci_commit($sql___func___con);
    apiResponse(true, $n ? "User removed from the profile." : "The user no longer has this profile.", ['profile' => eppProfGet($id)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("removeProfileUser: " . $e->getMessage());
    apiResponse(false, "Unable to remove the user. Please try again.", null, 500);
}

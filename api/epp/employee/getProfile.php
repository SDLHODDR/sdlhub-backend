<?php
/*
 * One profile with what it grants and who holds it.
 * Request: GET ?code= (PROFILE_ID)
 */

require_once __DIR__ . "/profileCommon.php";

try {
    eppProfAccess($empCode);
    $profile = eppProfGet(trim((string)($_GET['code'] ?? '')));
    if (!$profile) {
        apiResponse(false, "Profile not found.", null, 404);
    }
    apiResponse(true, "OK", $profile);
} catch (Throwable $e) {
    error_log("getProfile: " . $e->getMessage());
    apiResponse(false, "Unable to load the profile. Please try again.", null, 500);
}

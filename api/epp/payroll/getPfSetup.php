<?php
/*
 * PF Calculation page start-up.
 * Response: { sites (the user's) }
 */

require_once __DIR__ . "/pfCommon.php";

try {
    eppPfAccess($empCode);
    apiResponse(true, "OK", ['sites' => eppVndUserSites($empCode)]);
} catch (Throwable $e) {
    error_log("getPfSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

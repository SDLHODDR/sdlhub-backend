<?php
/*
 * Upload Month AD File page start-up.
 * Response: { periods (of the login year), adCodes, maxRows }
 */

require_once __DIR__ . "/monthAdCommon.php";

try {
    eppMadAccess($empCode);
    apiResponse(true, "OK", ['periods' => eppMadPeriods(), 'adCodes' => eppMadAdCodes(), 'maxRows' => EPP_MAD_MAX_ROWS]);
} catch (Throwable $e) {
    error_log("getMonthAdSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

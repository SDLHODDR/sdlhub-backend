<?php
/*
 * Delete Attd-Payroll page start-up.
 * Response: { periods }
 */

require_once __DIR__ . "/attdDelCommon.php";

try {
    eppAdlAccess($empCode);
    apiResponse(true, "OK", ['periods' => eppAdlPeriods()]);
} catch (Throwable $e) {
    error_log("getAttdDelSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

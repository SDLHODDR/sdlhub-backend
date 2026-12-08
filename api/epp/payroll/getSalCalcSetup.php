<?php
/*
 * Salary Calculation page start-up.
 * Response: { months, arrearMonths, sites, types }
 */

require_once __DIR__ . "/salCalcCommon.php";

try {
    eppSlcAccess($empCode);
    apiResponse(true, "OK", [
        'months'       => eppSlcMonths(),
        'arrearMonths' => eppSlcArrearMonths(),
        'sites'        => eppVndUserSites($empCode),
        'types'        => eppVndFixed(EPP_SLC_TYPES),
    ]);
} catch (Throwable $e) {
    error_log("getSalCalcSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

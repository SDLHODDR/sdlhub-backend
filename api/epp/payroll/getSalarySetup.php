<?php
/*
 * Salary Structure page start-up.
 * Response: { canEdit, sites, adCodes, types }
 */

require_once __DIR__ . "/salaryCommon.php";

try {
    $mode = eppSalAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'sites'   => eppSalSites(),
        'adCodes' => eppSalAdCodes(),
        'types'   => eppVndFixed(EPP_SAL_TYPES),
    ]);
} catch (Throwable $e) {
    error_log("getSalarySetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

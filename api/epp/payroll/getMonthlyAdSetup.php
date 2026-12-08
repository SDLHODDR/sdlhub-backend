<?php
/*
 * Monthly AD page start-up.
 * Response: { canEdit, sites (the user's), periods (login year), adCodes, types }
 */

require_once __DIR__ . "/monthlyAdCommon.php";

try {
    $mode = eppMoaAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'sites'   => eppVndUserSites($empCode),
        'periods' => eppMoaPeriods(),
        'adCodes' => eppVndOpts(multiRec("SELECT TRIM(AD_CODE) AS V, DESCR AS D FROM BCS_ALLW_DEDN WHERE STATUS = 'A' ORDER BY AD_CODE") ?: []),
        'types'   => eppVndFixed(EPP_MOA_TYPES),
    ]);
} catch (Throwable $e) {
    error_log("getMonthlyAdSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

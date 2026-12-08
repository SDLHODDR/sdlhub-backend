<?php
/*
 * An employee's monthly AD rows.
 * Request: GET ?emp=
 * Response: { employee, rows: [{id, AD_CODE, DESCR, MONTH_CODE, TYPE, AMOUNT, status}], inProcess, unsent, openTask }
 */

require_once __DIR__ . "/monthlyAdCommon.php";

try {
    eppMoaAccess($empCode);
    apiResponse(true, "OK", eppMoaGet(eppMoaRequireEmployee($_GET['emp'] ?? '')));
} catch (Throwable $e) {
    error_log("getMonthlyAd: " . $e->getMessage());
    apiResponse(false, "Unable to load the monthly AD. Please try again.", null, 500);
}

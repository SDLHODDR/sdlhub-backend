<?php
/*
 * Account Period: one period with its months.
 * Request:  GET ?code=   (exactly as listed)
 * Response: { code, fromDate, toDate (YYYY-MM-DD), docPrefix, status, changedOn, changedBy,
 *             months: [{code, from, to}] }
 */

require_once __DIR__ . "/acctPeriodCommon.php";

try {
    eppApAccess($empCode);
    $code = (string)($_GET['code'] ?? '');
    $row = $code === '' ? null : eppApGet($code);
    if (!$row) {
        apiResponse(false, "This period no longer exists. Please reload.", null, 404);
    }
    apiResponse(true, "Period loaded.", $row);
} catch (Throwable $e) {
    error_log("getAcctPeriod: " . $e->getMessage());
    apiResponse(false, "Unable to load the period.", null, 500);
}

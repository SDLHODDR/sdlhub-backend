<?php
/*
 * Get Data: the month's payslip PDFs of the site's employees in the group range.
 * Request: GET ?site&period&grpFrom&grpTo
 * Response: { rows: [{code, name, group, groupLabel, file, size, mailed}] }
 */

require_once __DIR__ . "/payslipGenCommon.php";

try {
    eppPsgAccess($empCode);
    [$site, $period, $grpFrom, $grpTo] = eppPsgScope($_GET, $empCode);
    apiResponse(true, "OK", ['rows' => eppPsgFiles($site, $period, $grpFrom, $grpTo)]);
} catch (Throwable $e) {
    error_log("getPayslipGenFiles: " . $e->getMessage());
    apiResponse(false, "Unable to load the payslips. Please try again.", null, 500);
}

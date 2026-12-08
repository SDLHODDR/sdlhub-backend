<?php
/*
 * Generate Payslip process groups of a site and month.
 * Request: GET ?site&period
 * Response: { options: [{value, label}] }
 */

require_once __DIR__ . "/payslipGenCommon.php";

try {
    eppPsgAccess($empCode);
    $site = mb_strtoupper(trim((string)($_GET['site'] ?? '')));
    $period = trim((string)($_GET['period'] ?? ''));
    if (!in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)
        || !in_array($period, array_column(eppPsgPeriods(), 'value'), true)) {
        apiResponse(false, "Please select the site code and month.", null, 400);
    }
    apiResponse(true, "OK", ['options' => eppPsgGroups($site, $period)]);
} catch (Throwable $e) {
    error_log("getPayslipGenGroups: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}

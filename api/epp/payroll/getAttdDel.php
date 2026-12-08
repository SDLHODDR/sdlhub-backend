<?php
/*
 * The period's employees with attendance, payroll or arrears.
 * Request: GET ?period=
 * Response: { period, rows: [{code, name, site, procGroup, department, attendance, payroll, arrears, voucher}] }
 */

require_once __DIR__ . "/attdDelCommon.php";

try {
    eppAdlAccess($empCode);
    $period = eppAdlPeriod($_GET['period'] ?? '');
    apiResponse(true, "OK", ['period' => $period, 'rows' => eppAdlRows($period)]);
} catch (Throwable $e) {
    error_log("getAttdDel: " . $e->getMessage());
    apiResponse(false, "Unable to load the data. Please try again.", null, 500);
}

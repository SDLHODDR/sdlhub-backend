<?php
/*
 * Attendance Calculation page start-up.
 * Response: { periods, sites, period (this month when in the list) }
 */

require_once __DIR__ . "/attdCalcCommon.php";

try {
    eppAtcAccess($empCode);
    $periods = eppAtcPeriods();
    $now = date('Ym');
    apiResponse(true, "OK", [
        'periods' => $periods,
        'sites'   => eppVndUserSites($empCode),
        'period'  => in_array($now, array_column($periods, 'value'), true) ? $now : '',
    ]);
} catch (Throwable $e) {
    error_log("getAttdCalcSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

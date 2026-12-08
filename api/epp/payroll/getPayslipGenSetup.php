<?php
/*
 * Generate Payslip page start-up.
 * Response: { periods, sites, period (last month when in the list, as before), mailOn }
 */

require_once __DIR__ . "/payslipGenCommon.php";

try {
    eppPsgAccess($empCode);
    $periods = eppPsgPeriods();
    $last = date('Ym', strtotime('first day of last month'));
    apiResponse(true, "OK", [
        'periods' => $periods,
        'sites'   => eppVndUserSites($empCode),
        'period'  => in_array($last, array_column($periods, 'value'), true) ? $last : '',
        'mailOn'  => ($_ENV['EPP_PAYSLIP_MAIL'] ?? '') === '1',
    ]);
} catch (Throwable $e) {
    error_log("getPayslipGenSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

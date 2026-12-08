<?php
/*
 * Salary Voucher page start-up.
 * Response: { months, sites, types, period (this month when in the list) }
 */

require_once __DIR__ . "/salVouchCommon.php";

try {
    eppSvcAccess($empCode);
    $months = eppSvcMonths();
    $now = date('Ym');
    apiResponse(true, "OK", [
        'months' => $months,
        'sites'  => eppVndUserSites($empCode),
        'types'  => eppVndFixed(EPP_SVC_TYPES),
        'period' => in_array($now, array_column($months, 'value'), true) ? $now : '',
    ]);
} catch (Throwable $e) {
    error_log("getSalVouchSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

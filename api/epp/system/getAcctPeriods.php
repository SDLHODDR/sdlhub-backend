<?php
/*
 * Account Period: the periods for the picker and the field sizes.
 * Response: { list: [{code, label, status, fromDate, toDate, docPrefix, changedOn, changedBy}], sizes: {CODE, DOC_PREFIX}, statuses: [{value, label}] }
 */

require_once __DIR__ . "/acctPeriodCommon.php";

try {
    eppApAccess($empCode);
    $sizes = eppApSizes();
    apiResponse(true, "Periods loaded.", [
        'list'     => eppApList(),
        'sizes'    => ['CODE' => $sizes['CODE'], 'DOC_PREFIX' => $sizes['DOC_PREFIX']],
        'statuses' => array_map(fn($v, $l) => ['value' => $v, 'label' => $l], array_keys(EPP_AP_STATUSES), EPP_AP_STATUSES),
    ]);
} catch (Throwable $e) {
    error_log("getAcctPeriods: " . $e->getMessage());
    apiResponse(false, "Unable to load the periods.", null, 500);
}

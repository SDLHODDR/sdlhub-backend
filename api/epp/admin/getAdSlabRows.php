<?php
/*
 * Every slab of every AD code, for the AD Slabs table view.
 * Response: [{code (slab ID), adCode, adName, slabNo, EFF_DATE, EXP_DATE, AMOUNT, MIN_BASE_AMT, MAX_BASE_AMT, current}]
 */

require_once __DIR__ . "/adSlabCommon.php";

try {
    eppAdsAccess($empCode);
    apiResponse(true, "OK", eppAdsAll());
} catch (Throwable $e) {
    error_log("getAdSlabRows: " . $e->getMessage());
    apiResponse(false, "Unable to load the slabs. Please try again.", null, 500);
}

<?php
/*
 * AD Slabs page start-up.
 * Response: { canEdit, adCodes: [{code, label}] }
 */

require_once __DIR__ . "/adSlabCommon.php";

try {
    $mode = eppAdsAccess($empCode);
    apiResponse(true, "OK", ['canEdit' => $mode === 'edit', 'adCodes' => eppAdsCodes()]);
} catch (Throwable $e) {
    error_log("getAdSlabSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

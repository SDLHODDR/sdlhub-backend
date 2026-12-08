<?php
/*
 * An AD code's slabs.
 * Request: GET ?code=
 * Response: { code, name, slabOption, rows: [{id, slabNo, EFF_DATE, EXP_DATE, AMOUNT, MIN_BASE_AMT, MAX_BASE_AMT, current}] }
 */

require_once __DIR__ . "/adSlabCommon.php";

try {
    eppAdsAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    $data = $code === '' ? null : eppAdsGet($code);
    if (!$data) {
        apiResponse(false, "AD code not found.", null, 404);
    }
    apiResponse(true, "OK", $data);
} catch (Throwable $e) {
    error_log("getAdSlabs: " . $e->getMessage());
    apiResponse(false, "Unable to load the slabs. Please try again.", null, 500);
}

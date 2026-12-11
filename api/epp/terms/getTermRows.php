<?php
/*
 * Every row of a Terms page, for its table view.
 * Request: GET ?kind= (purchase, ...)
 * Response: [{code, status, changedOn, changedBy, values: {FIELD: value}}]
 */

require_once __DIR__ . "/termsCommon.php";

try {
    $kind = strtolower(trim((string)($_GET['kind'] ?? '')));
    $cfg = eppTermConfig($kind);
    eppTermAccess($cfg, $empCode);
    apiResponse(true, "OK", eppTermRows($cfg));
} catch (Throwable $e) {
    error_log("getTermRows: " . $e->getMessage());
    apiResponse(false, "Unable to load the records. Please try again.", null, 500);
}

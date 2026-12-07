<?php
/*
 * One GRN to correct (see eppGrnGet).
 * Request: GET ?id=
 */

require_once __DIR__ . "/grnCorrectionCommon.php";

try {
    $id = eppItemText($_GET['id'] ?? '');
    if ($id === '') {
        apiResponse(false, "Please select a GRN.", null, 400);
    }
    $grn = eppGrnGet($id);
    if (!$grn) {
        apiResponse(false, "This GRN can't be corrected (not found in your site and year, not confirmed, or already vouched).", null, 404);
    }
    apiResponse(true, "OK", $grn);
} catch (Throwable $e) {
    error_log("getGrnCorrection: " . $e->getMessage());
    apiResponse(false, "Unable to load the GRN. Please try again.", null, 500);
}

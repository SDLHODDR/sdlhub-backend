<?php
/*
 * Despatch correction: one despatch (see eppDspGet).
 * Request:  GET ?id=
 */

require_once __DIR__ . "/despatchCorrectionCommon.php";

try {
    $id = eppItemText($_GET['id'] ?? '');
    $desp = $id === '' ? null : eppDspGet($id);
    if (!$desp) {
        apiResponse(false, "This despatch can't be corrected (not confirmed, not in this site / year, or fully settled).", null, 404);
    }
    apiResponse(true, "OK", $desp);
} catch (Throwable $e) {
    error_log("getDespatchCorrection: " . $e->getMessage());
    apiResponse(false, "Unable to load the despatch. Please try again.", null, 500);
}

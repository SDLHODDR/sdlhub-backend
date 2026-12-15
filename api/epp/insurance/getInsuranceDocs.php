<?php
/*
 * Insurance Docs: the page's data.
 * Request:  GET  -> { fy, rows: [{docId, title, checked, id, fileName, flag}], list }
 */

require_once __DIR__ . "/insuranceCommon.php";

$access = eppItemAccess($empCode, EPP_INSD_PROC, EPP_INSD_SCREEN);
try {
    $fy = eppInsFy();
    apiResponse(true, EPP_INSD_SCREEN, ['fy' => $fy, 'rows' => eppInsDocRows($fy), 'list' => eppInsDocList()]);
} catch (Throwable $e) {
    error_log("getInsuranceDocs: " . $e->getMessage());
    apiResponse(false, "Unable to load the insurance documents.", null, 500);
}

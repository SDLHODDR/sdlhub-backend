<?php
/*
 * Change Dispatch Date: the ticked despatches get the new date.
 * Request:  POST { site, ids: [DESP_ID] }
 * Response: { updated, date, rows }
 */

require_once __DIR__ . "/dispDateCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCddAccess($empCode, true);
    $site = eppCddSite($empCode, strtoupper(trim((string)($data['site'] ?? ''))));
    $n = eppCddUpdate($site, (array)($data['ids'] ?? []), $empCode);
    oci_commit($sql___func___con);
    $date = eppCddDate();
    apiResponse(true, "{$n} despatch(es) dated " . date('d-M-Y', strtotime($date)) . ".", [
        'updated' => $n,
        'date'    => $date,
        'rows'    => eppCddRows($site),
    ]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDispDate: " . $e->getMessage());
    apiResponse(false, "Unable to change the despatch date. Please try again.", null, 500);
}

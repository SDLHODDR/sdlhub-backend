<?php
/*
 * Change Dispatch Date / Change Order Date: the ticked records get the new date.
 * Request:  POST { kind: desp|order, site, ids: [...] }
 * Response: { updated, date, rows }
 */

require_once __DIR__ . "/changeDateCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $k = eppChdKind((string)($data['kind'] ?? ''));
    eppChdAccess($k, $empCode, true);
    $site = eppChdSite($empCode, strtoupper(trim((string)($data['site'] ?? ''))));
    $n = eppChdUpdate($k, $site, (array)($data['ids'] ?? []), $empCode);
    oci_commit($sql___func___con);
    $date = eppChdDate();
    apiResponse(true, "{$n} {$k['noun']} dated " . date('d-M-Y', strtotime($date)) . ".", [
        'updated' => $n,
        'date'    => $date,
        'rows'    => eppChdRows($k, $site),
    ]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveChangeDate: " . $e->getMessage());
    apiResponse(false, "Unable to change the date. Please try again.", null, 500);
}

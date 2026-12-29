<?php
/*
 * Change Dispatch Date / Change Order Date.
 * Request:  GET ?kind=desp|order[&site=<SITE_CODE>]
 * Response: { canEdit, sites, date, rows|null }   (rows only with a site: Get Data)
 */

require_once __DIR__ . "/changeDateCommon.php";

try {
    $k = eppChdKind((string)($_GET['kind'] ?? ''));
    $access = eppChdAccess($k, $empCode);
    $site = strtoupper(trim((string)($_GET['site'] ?? '')));
    $rows = $site !== '' ? eppChdRows($k, eppChdSite($empCode, $site)) : null;
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'sites'   => eppVndUserSites($empCode),
        'date'    => eppChdDate(),
        'rows'    => $rows,
    ]);
} catch (Throwable $e) {
    error_log("getChangeDate: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}

<?php
/*
 * Retail Sales: the web orders of today plus every one not yet invoiced.
 * Request:  GET
 * Response: { canEdit, site, date, orders: [...], counts: {lines, toOrder, noLots, toInvoice, shortLots} }
 */

require_once __DIR__ . "/retailCommon.php";

try {
    $access = eppRtlAccess($empCode);
    $site = eppTaskSite();
    $date = eppRtlDate();
    $loaded = eppRtlLoad($site, $date);
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'site'    => $site,
        'date'    => $date,
    ] + $loaded);
} catch (Throwable $e) {
    error_log("getRetail: " . $e->getMessage());
    apiResponse(false, "Unable to load the retail sales. Please try again.", null, 500);
}

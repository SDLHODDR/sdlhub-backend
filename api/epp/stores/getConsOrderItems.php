<?php
/*
 * Consumption Order: the items that can be added to a New order.
 * Request:  GET ?no=<CONS_ORDER>
 * Response: [{ value, label, unit }]   (the site's active items of its series not in it yet)
 */

require_once __DIR__ . "/consOrderCommon.php";

try {
    eppCoAccess($empCode, true);
    $site = eppCoSite();
    $no = mb_strtoupper(trim((string)($_GET['no'] ?? '')));
    apiResponse(true, "OK", eppCoItemOptions(eppCoEditable($no, $site)));
} catch (Throwable $e) {
    error_log("getConsOrderItems: " . $e->getMessage());
    apiResponse(false, "Unable to load the items. Please try again.", null, 500);
}

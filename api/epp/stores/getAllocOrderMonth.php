<?php
/*
 * Allocation Order: the site's orders of a month (the toggle list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ id, date, itemSer, customer, remarks, lines, ordered, issued, madeBy, status, statusText }]
 */

require_once __DIR__ . "/allocOrderCommon.php";

try {
    eppAloAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppAloMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getAllocOrderMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the allocation orders. Please try again.", null, 500);
}

<?php
/*
 * Consumption Order: the site's orders of a month (the list beside the picker).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ consOrder, date, itemSer, remarks, lines, orderedBy, status, statusText }]
 */

require_once __DIR__ . "/consOrderCommon.php";

try {
    eppCoAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppCoMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getConsOrderMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the consumption orders. Please try again.", null, 500);
}

<?php
/*
 * Destruction Stock: the site's destructions of a month (the toggle list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ tranId, date, itemSer, remarks, lines, amount, madeBy, status, statusText }]
 */

require_once __DIR__ . "/destructCommon.php";

try {
    eppSdsAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppSdsMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getDestructMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the destructions. Please try again.", null, 500);
}

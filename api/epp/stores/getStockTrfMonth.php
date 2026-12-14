<?php
/*
 * Stock Transfer - Site: the site's transfers of a month (the toggle list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ tranId, date, siteTo, remarks, lines, amount, madeBy, status, statusText }]
 */

require_once __DIR__ . "/stockTrfCommon.php";

try {
    eppStfAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppStfMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getStockTrfMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the stock transfers. Please try again.", null, 500);
}

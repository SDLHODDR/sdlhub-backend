<?php
/*
 * Allocation Issue: the site's issues of a month (the toggle list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ id, orderId, date, itemSer, customer, remarks, refNo, qty, amount, madeBy }]
 */

require_once __DIR__ . "/allocIssueCommon.php";

try {
    eppAliAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppAliMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getAllocIssueMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the allocation issues. Please try again.", null, 500);
}

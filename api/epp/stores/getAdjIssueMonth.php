<?php
/*
 * Adjustment Issue: the site's adjustment issues of a month (the list beside the picker).
 * Request:  GET ?month=YYYY-MM[&type=I|R]
 * Response: [{ tranId, date, itemSer, remarks, lines, madeBy, status, statusText }]
 */

require_once __DIR__ . "/adjIssueCommon.php";

try {
    $type = eppAdiType($_GET['type'] ?? 'I');
    eppAdiAccess($empCode, false, $type);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppAdiMonth($site, $m, $type) : []);
} catch (Throwable $e) {
    error_log("getAdjIssueMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the adjustments. Please try again.", null, 500);
}

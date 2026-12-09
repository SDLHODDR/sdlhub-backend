<?php
/*
 * PO Amendment: the site's amendments of a month (the old list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ amdNo, date, poNo, supplier, remarks, lines, status, statusText }]
 */

require_once __DIR__ . "/poAmdCommon.php";

try {
    eppPamAccess($empCode, true);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    apiResponse(true, "OK", eppPamMonth(eppPoSite(), $m));
} catch (Throwable $e) {
    error_log("getPoAmdMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the amendments. Please try again.", null, 500);
}

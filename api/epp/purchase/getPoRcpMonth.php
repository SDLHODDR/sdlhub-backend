<?php
/*
 * Purchase Receipt: the site's receipts of a month (the old list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ tranId, date, poNo, supplier, dcNo, amount, taxAmt, total, status, statusText }]
 */

require_once __DIR__ . "/prcCommon.php";

try {
    eppPrcAccess($empCode, true);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    apiResponse(true, "OK", eppPrcMonth(eppPoSite(), $m));
} catch (Throwable $e) {
    error_log("getPoRcpMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the receipts. Please try again.", null, 500);
}

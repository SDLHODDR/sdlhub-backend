<?php
/*
 * Material Gatepass (P-Ret): the site's gatepasses of a month (the toggle list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ mpassNo, date, supplier, transName, boxes, lrNo, lorryNo, lines, madeBy, status, statusText }]
 */

require_once __DIR__ . "/matGpassCommon.php";

try {
    eppMgpAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppMgpMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getMatGpassMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the gatepasses. Please try again.", null, 500);
}

<?php
/*
 * Indent: the site's indents of a month (the list beside the picker).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ indNo, date, itemSer, remarks, lines, requestedBy, status, statusText }]
 */

require_once __DIR__ . "/indentCommon.php";

try {
    eppIndAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppIndMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getIndentMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the indents. Please try again.", null, 500);
}

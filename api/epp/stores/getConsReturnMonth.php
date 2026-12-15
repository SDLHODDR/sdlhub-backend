<?php
/*
 * Consumption Return: the site's returns of a month (the toggle list).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ tranId, date, consOrder, item, remarks, lines, quantity, amount, madeBy, status, statusText }]
 */

require_once __DIR__ . "/consReturnCommon.php";

try {
    eppCrtAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppCrtMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getConsReturnMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the consumption returns. Please try again.", null, 500);
}

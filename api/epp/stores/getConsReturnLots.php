<?php
/*
 * Consumption Return: an item's issued lots, for a new return (the old page's Get Data).
 * Request:  GET ?item=<ITEM_CODE>
 * Response: { lines } as getConsReturn.php's
 */

require_once __DIR__ . "/consReturnCommon.php";

try {
    eppCrtAccess($empCode, true);
    $site = eppAdiSite();
    $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));
    if ($item === '') {
        apiResponse(false, "Please select the item.", null, 400);
    }
    apiResponse(true, "OK", ['lines' => array_values(eppCrtIssued($site, $item))]);
} catch (Throwable $e) {
    error_log("getConsReturnLots: " . $e->getMessage());
    apiResponse(false, "Unable to load the item's issued lots. Please try again.", null, 500);
}

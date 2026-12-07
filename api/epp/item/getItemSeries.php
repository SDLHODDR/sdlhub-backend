<?php
/*
 * One item series with its site rows.
 * Request: GET ?code=
 */

require_once __DIR__ . "/itemSeriesCommon.php";

try {
    $code = eppItemText($_GET['code'] ?? '');
    if ($code === '') {
        apiResponse(false, "Please select an item series.", null, 400);
    }
    $series = eppIserGet($code);
    if (!$series) {
        apiResponse(false, "Item series not found.", null, 404);
    }
    apiResponse(true, "OK", $series);
} catch (Throwable $e) {
    error_log("getItemSeries: " . $e->getMessage());
    apiResponse(false, "Unable to load the item series. Please try again.", null, 500);
}

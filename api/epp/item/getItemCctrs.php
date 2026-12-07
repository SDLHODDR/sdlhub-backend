<?php
/*
 * Item Series: active cost centres of an account.
 * Request: GET ?acct=     Response: [{value, label}]
 */

require_once __DIR__ . "/itemSeriesCommon.php";

try {
    apiResponse(true, "OK", eppItemCctrs(eppItemText($_GET['acct'] ?? '')));
} catch (Throwable $e) {
    error_log("getItemCctrs: " . $e->getMessage());
    apiResponse(false, "Unable to load the cost centres.", null, 500);
}

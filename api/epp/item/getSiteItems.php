<?php
/*
 * The EPP site's items matching a search (code or description), for the picker.
 * Request: GET ?q=     Response: [{value, label}] (at most 50)
 */

require_once __DIR__ . "/siteItemCommon.php";

try {
    eppSitmAccess($empCode);
    apiResponse(true, "OK", eppItemSearch((string)($_GET['q'] ?? ''), eppSitmSite($empCode)));
} catch (Throwable $e) {
    error_log("getSiteItems: " . $e->getMessage());
    apiResponse(false, "Unable to search the items.", null, 500);
}

<?php
/*
 * One item at the EPP site (or, with ?task=, at that task's site).
 * Request: GET ?code= [&task=]
 */

require_once __DIR__ . "/siteItemCommon.php";

try {
    eppSitmAccess($empCode);
    $site = eppSitmSite($empCode, trim((string)($_GET['task'] ?? '')));
    $code = eppItemText($_GET['code'] ?? '');
    if ($code === '') {
        apiResponse(false, "Please select an item.", null, 400);
    }
    $item = eppSitmGet($code, $site);
    if (!$item) {
        apiResponse(false, "This item isn't kept at site {$site}.", null, 404);
    }
    apiResponse(true, "OK", $item);
} catch (Throwable $e) {
    error_log("getSiteItem: " . $e->getMessage());
    apiResponse(false, "Unable to load the site item. Please try again.", null, 500);
}

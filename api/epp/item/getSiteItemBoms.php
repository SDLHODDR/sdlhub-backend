<?php
/*
 * Confirmed, active BOMs matching a search, for the Site Items BOM field.
 * Request: GET ?q=     Response: [{value, label}] (at most 50)
 */

require_once __DIR__ . "/siteItemCommon.php";

try {
    eppSitmAccess($empCode);
    apiResponse(true, "OK", eppSitmBoms((string)($_GET['q'] ?? '')));
} catch (Throwable $e) {
    error_log("getSiteItemBoms: " . $e->getMessage());
    apiResponse(false, "Unable to search the BOMs.", null, 500);
}
